<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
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
    public function test_incomplete_or_invalid_source_versions_bypass_results_and_search_once(array $reply): void
    {
        $redis = $this->redisClient();
        $redis->sourceReply = $reply;
        $mapping = ['mappings' => ['properties' => ['rank' => ['type' => 'integer']]]];
        $client = new FakeEsClient(['first' => $mapping, 'second' => $mapping], [
            'hits' => ['total' => ['value' => 1], 'hits' => [['_id' => '1', '_source' => ['rank' => 42]]]],
        ]);
        ClientCache::register($client, $this->redisCache($redis));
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
