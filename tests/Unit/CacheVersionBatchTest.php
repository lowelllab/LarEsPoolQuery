<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Cache\TaggedCache;
use Illuminate\Cache\TagSet;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Lowell\EsQueryBuilder\Cache\CacheUnavailable;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class CacheVersionBatchTest extends TestCase
{
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if ($this->directory !== null) {
            (new Filesystem())->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    private function fileStore(): FileStore
    {
        $this->directory = sys_get_temp_dir() . '/esqb-batch-' . bin2hex(random_bytes(8));
        return new FileStore(new Filesystem(), $this->directory);
    }

    public function test_file_batch_deduplicates_and_rechecks_missing_versions_under_lock(): void
    {
        $store = $this->fileStore();
        $store->forever('known', '0');
        $cache = new Repository($store);
        $events = new Dispatcher();
        $cache->setEventDispatcher($events);
        $batches = [];
        $events->listen(RetrievingManyKeys::class, static function ($event) use (&$batches): void {
            $batches[] = $event->keys;
        });
        $events->listen(CacheMissed::class, static function ($event) use ($store): void {
            if ($event->key === 'racing') {
                // 模拟另一进程在批读之后、初始化加锁之前已发布新版本。
                $store->forever('racing', 83);
            }
        });

        $versions = QueryCacheManager::versions(['known', 'racing', 'known', 'missing'], $cache);
        $this->assertSame([['known', 'racing', 'missing']], $batches);
        $this->assertGreaterThan(0, $versions['missing']);
        $this->assertSame(['known' => 0, 'racing' => 83, 'missing' => $store->get('missing')], $versions);
    }

    public function test_custom_repository_and_tags_keep_their_own_key_resolution(): void
    {
        $store = $this->fileStore();
        $store->forever('a', 1);
        $store->forever('b', 2);
        $custom = new class($store) extends Repository {
            public function get($key, $default = null): mixed
            {
                return parent::get('private:' . $key, $default);
            }
        };
        $store->forever('private:a', 11);
        $store->forever('private:b', 12);
        $tagged = new TaggedCache($store, new TagSet($store, ['tenant']));
        $tagged->forever('a', 21);
        $tagged->forever('b', 22);
        $events = new Dispatcher();
        $events->listen(RetrievingManyKeys::class, fn () => $this->fail('Unexpected batch read.'));
        $custom->setEventDispatcher($events);
        $tagged->setEventDispatcher($events);

        $this->assertSame(['a' => 11, 'b' => 12], QueryCacheManager::versions(['a', 'b'], $custom));
        $this->assertSame(['a' => 21, 'b' => 22], QueryCacheManager::versions(['a', 'b'], $tagged));
    }

    public function test_unknown_store_keeps_using_single_key_reads(): void
    {
        $cache = new Repository(new class extends ArrayStore {
            public function many(array $keys): array
            {
                throw new RuntimeException('This store only supports get().');
            }
        });
        $cache->forever('a', 31);
        $cache->forever('b', 32);

        $this->assertSame(['a' => 31, 'b' => 32], QueryCacheManager::versions(['a', 'b'], $cache));
    }

    public function test_redis_batches_are_bounded_and_preserve_prefix_and_order(): void
    {
        $redis = $this->redisClient();
        $cache = $this->redisCache($redis);
        $keys = array_map(static fn (int $n) => 'key-' . $n, range(1, 257));
        $prefixed = array_map(static fn (string $key) => 'tenant:' . $key, $keys);
        $redis->values = array_combine($prefixed, array_map('strval', range(1, 257)));

        $versions = QueryCacheManager::versions([...$keys, $keys[0]], $cache);
        $this->assertSame(array_combine($keys, range(1, 257)), $versions);
        $this->assertSame(array_chunk($prefixed, 256), $redis->batches);
        $this->assertSame([], $redis->reads);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([100])]
    #[TestWith([256])]
    #[TestWith([257])]
    public function test_unrelated_pending_version_keeps_hot_batch_boundaries(int $size): void
    {
        $redis = $this->redisClient();
        $cache = $this->redisCache($redis);
        $redis->values['tenant:cold'] = '13';
        $redis->offline = true;
        $this->assertFalse(QueryCacheManager::invalidate('cold', 'cold', $cache));
        $redis->offline = false;
        $keys = array_map(static fn (int $n) => "hot-$n", range(1, $size));
        $prefixed = array_map(static fn (string $key) => "tenant:$key", $keys);

        $this->assertSame(array_fill_keys($keys, 7), QueryCacheManager::versions([...$keys, $keys[0]], $cache));
        $this->assertSame($size === 1 ? $prefixed : [], $redis->reads);
        $this->assertSame($size === 1 ? [] : array_chunk($prefixed, 256), $redis->batches);
        $this->assertSame('13', $redis->values['tenant:cold']);
        $this->assertSame(14, QueryCacheManager::version('cold', $cache));
    }

    public function test_pending_keys_are_repaired_individually_without_splitting_or_reordering_the_batch(): void
    {
        $redis = $this->redisClient();
        $cache = $this->redisCache($redis);
        $redis->values = ['tenant:a' => '13', 'tenant:b' => '5', 'tenant:c' => '22'];
        $redis->offline = true;
        foreach (['a', 'b', 'c'] as $key) {
            $this->assertFalse(QueryCacheManager::invalidate($key, $key, $cache));
        }
        $redis->offline = false;
        $hot = array_map(static fn (int $n) => "hot-$n", range(1, 256));
        $expected = ['a' => 14] + array_fill_keys($hot, 7) + ['b' => 6];
        $this->assertSame($expected, QueryCacheManager::versions(['a', ...$hot, 'a', 'b'], $cache));
        $this->assertSame([array_map(static fn (string $key) => "tenant:$key", $hot)], $redis->batches);
        $this->assertSame('22', $redis->values['tenant:c']);
        $this->assertSame(['c' => 23], QueryCacheManager::versions(['c', 'c'], $cache));
        $this->assertSame([], $redis->reads);
    }

    public function test_failed_repair_never_returns_an_old_or_partial_snapshot(): void
    {
        $redis = $this->redisClient();
        $cache = $this->redisCache($redis);
        $redis->values = ['tenant:cold' => '12', 'tenant:pending' => '14'];
        $redis->offline = true;
        foreach (['cold', 'pending'] as $key) {
            $this->assertFalse(QueryCacheManager::invalidate($key, $key, $cache));
        }
        try {
            QueryCacheManager::versions(['hot', 'cold', 'other'], $cache);
            $this->fail('A failed increment must bypass the entire snapshot.');
        } catch (CacheUnavailable) {
            $this->assertSame('12', $redis->values['tenant:cold']);
        }
        $redis->offline = false;
        $redis->batches = [];
        $expected = ['pending' => 15, 'cold' => 13];
        $this->assertSame($expected, QueryCacheManager::versions(array_keys($expected), $cache));
        $this->assertSame([], $redis->batches);
        $this->assertSame($expected, QueryCacheManager::versions(array_keys($expected), $cache));
        $this->assertSame([['tenant:pending', 'tenant:cold']], $redis->batches);
    }

    public function test_a_later_batch_can_invalidate_an_already_read_version(): void
    {
        $redis = $this->redisClient();
        $redis->values['tenant:first'] = '3';
        $cache = $this->redisCache($redis);
        $events = new Dispatcher();
        $cache->setEventDispatcher($events);
        $events->listen(CacheHit::class, function ($event) use ($events, $redis, $cache): void {
            if ($event->key === 'hot-256') {
                $events->forget(CacheHit::class);
                $redis->offline = true;
                $this->assertFalse(QueryCacheManager::invalidate('first', 'first', $cache));
                $redis->offline = false;
            }
        });
        $keys = ['first', ...array_map(static fn (int $n) => "hot-$n", range(1, 256))];
        try {
            QueryCacheManager::versions($keys, $cache);
            $this->fail('A later batch invalidated the first version.');
        } catch (CacheUnavailable) {
            $this->assertCount(2, $redis->batches);
        }
        $this->assertSame(4, QueryCacheManager::versions($keys, $cache)['first']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_reentrant_invalidation_during_file_repair_preserves_the_new_ticket(bool $batch): void
    {
        $store = $this->fileStore();
        $store->forever('cold', 5);
        $store->forever('hot', 7);
        $store->forever('other', 9);
        $cache = new Repository($store);
        $events = new Dispatcher();
        $cache->setEventDispatcher($events);
        $events->listen(ForgettingKey::class, static fn () => throw new RuntimeException('Cannot delete.'));
        $invalidate = fn () => QueryCacheManager::invalidate('cold', 'cold', $cache, wait: false);
        $lock = $store->lock('lock:cold', 10);
        $this->assertTrue($lock->get());
        $this->assertFalse($invalidate());
        $lock->release();

        $events->listen(KeyWritten::class, function () use ($events, $invalidate): void {
            $events->forget(KeyWritten::class);
            $this->assertFalse($invalidate());
        });
        $keys = ['hot', 'cold', 'other'];
        try {
            if ($batch) {
                QueryCacheManager::versions($keys, $cache);
            } else {
                QueryCacheManager::version('cold', $cache);
            }
            $this->fail('The first repair must not publish a version superseded by another failed write.');
        } catch (CacheUnavailable) {
            $this->assertSame(6, $store->get('cold'));
        }
        $this->assertSame(['hot' => 7, 'cold' => 7, 'other' => 9], QueryCacheManager::versions($keys, $cache));
    }

    public function test_redis_cluster_uses_only_single_key_reads(): void
    {
        $redis = $this->redisClient();
        $redis->values = ['tenant:a' => '3', 'tenant:b' => '8'];
        $cache = $this->redisCache($redis, true);
        $events = new Dispatcher();
        $events->listen(RetrievingManyKeys::class, fn () => $this->fail('Unexpected cluster batch.'));
        $cache->setEventDispatcher($events);

        $this->assertSame(['a' => 3, 'b' => 8], QueryCacheManager::versions(['a', 'b', 'a'], $cache));
        $this->assertSame(['tenant:a', 'tenant:b'], $redis->reads);
        $this->assertSame([], $redis->batches);
    }

    public function test_redis_initializes_missing_keys_atomically_and_keeps_a_concurrent_version(): void
    {
        $redis = $this->redisClient();
        $first = QueryCacheManager::indexKey('first');
        $second = QueryCacheManager::indexKey('second');
        $redis->sourceReply = [null, null];
        $redis->values['tenant:' . $first] = '92';

        $versions = QueryCacheManager::versions([$first, $second], $this->redisCache($redis));
        $this->assertSame(92, $versions[$first]);
        $this->assertGreaterThan(0, $versions[$second]);
        $this->assertSame((string) $versions[$second], $redis->values['tenant:' . $second]);
        $this->assertSame([], $redis->reads);
    }

    #[TestWith([['7']])]
    #[TestWith([['7', '-1']])]
    #[TestWith([['7'], true])]
    public function test_incomplete_or_invalid_source_versions_bypass_results_and_search_once(array $reply, bool $pending = false): void
    {
        $redis = $this->redisClient();
        $redis->sourceReply = $reply;
        $mapping = ['mappings' => ['properties' => ['rank' => ['type' => 'integer']]]];
        $sources = ['first' => $mapping, 'second' => $mapping];
        $cache = $this->redisCache($redis);
        if ($pending) {
            $sources['third'] = $mapping;
            $redis->offline = true;
            $this->assertFalse(QueryCacheManager::invalidate('third', QueryCacheManager::indexKey('third'), $cache));
            $redis->offline = false;
        }
        $client = new FakeEsClient($sources, [
            'hits' => ['total' => ['value' => 1], 'hits' => [['_id' => '1', '_source' => ['rank' => 42]]]],
        ]);
        ClientCache::register($client, $cache);
        $outcomes = [];
        Telemetry::register($client, ['observer' => static function (array $event) use (&$outcomes): void {
            if ($event['operation'] === 'cache.get') {
                $outcomes[] = $event['outcome'];
            }
        }]);
        $query = (new QueryBuilder($client, 'alias', ['cache_prefix' => 'result:']))->withCache();

        $this->assertSame([42], $query->get()->pluck('rank')->all());
        $this->assertContains([
            'tenant:' . QueryCacheManager::indexKey('first'),
            'tenant:' . QueryCacheManager::indexKey('second'),
        ], $redis->batches);
        $this->assertSame(['error', 'fallback'], $outcomes);
        $this->assertCount(1, array_keys(array_column($client->calls, 'method'), 'search', true));
        $this->assertSame([], array_filter($redis->reads, static fn ($key) => str_starts_with($key, 'tenant:result:')));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_invalidation_pending_before_or_during_batch_repairs_stale_version_once(bool $before): void
    {
        $redis = $this->redisClient();
        $key = QueryCacheManager::indexKey('source');
        $redis->values['tenant:' . $key] = '9';
        $cache = $this->redisCache($redis);
        $invalidate = function () use ($redis, $cache, $key): void {
            $redis->offline = true;
            $this->assertFalse(QueryCacheManager::invalidate('source', $key, $cache));
            $redis->offline = false;
        };
        if ($before) {
            $invalidate();
        } else {
            $events = new Dispatcher();
            $events->listen(CacheHit::class, static function ($event) use ($events, $invalidate): void {
                $events->forget(CacheHit::class);
                $invalidate();
            });
            $cache->setEventDispatcher($events);
        }

        $expected = ['other' => 7, $key => 10];
        $this->assertSame($expected, QueryCacheManager::versions(array_keys($expected), $cache));
        $this->assertCount($before ? 0 : 1, $redis->batches);
        $this->assertSame($expected, QueryCacheManager::versions(array_keys($expected), $cache));
        $this->assertCount($before ? 1 : 2, $redis->batches);
    }

    private function redisCache(object $redis, bool $cluster = false): Repository
    {
        $connection = $cluster ? new PredisClusterConnection($redis) : new PredisConnection($redis);
        $factory = $this->createStub(RedisFactory::class);
        $factory->method('connection')->willReturn($connection);
        return new Repository(new RedisStore($factory, 'tenant:'));
    }

    /** 只替换连接底层客户端，实际执行 Laravel 的前缀、反序列化和事件逻辑。 */
    private function redisClient(): object
    {
        return new class {
            public array $reads = [];
            public array $batches = [];
            public array $values = [];
            public ?array $sourceReply = null;
            public bool $offline = false;

            public function get(string $key): string
            {
                $this->reads[] = $key;
                return $this->values[$key] ?? '7';
            }

            public function mget(array $keys): array
            {
                $this->batches[] = $keys;
                if ($this->sourceReply !== null && in_array('tenant:' . QueryCacheManager::indexKey('first'), $keys, true)) {
                    return $this->sourceReply;
                }
                return array_map(fn ($key) => $this->values[$key] ?? '7', $keys);
            }

            public function eval(string $script, int $count, string $key, string $seed, string $increment): string
            {
                if ($this->offline) {
                    throw new RuntimeException('Redis unavailable.');
                }
                $current = $this->values[$key] ?? null;
                return $this->values[$key] = $current === null ? $seed : (string) ((int) $current + (int) $increment);
            }

            public function del(...$keys): never
            {
                throw new RuntimeException('Redis unavailable.');
            }
        };
    }
}
