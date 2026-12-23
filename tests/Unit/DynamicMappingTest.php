<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Closure;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class DynamicMappingTest extends TestCase
{
    private const TEXT = ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]];
    private string $directory;
    private Repository $cache;
    private DynamicMappingClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/esqb-mapping-' . bin2hex(random_bytes(8));
        $this->cache = new Repository(new FileStore(new Filesystem(), $this->directory));
        $this->client = new DynamicMappingClient();
        ClientCache::register($this->client, $this->cache);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->directory);
        parent::tearDown();
    }

    #[TestWith(['catalog', false])]
    #[TestWith(['read_alias', true])]
    public function test_only_implicit_missing_fields_revalidate_once_per_write(string $target, bool $evict): void
    {
        $reader = new QueryBuilder($this->client, $target, ['cache_enabled' => false]);
        $key = QueryCacheManager::indexKey('catalog');
        $reader->newQuery()->where('sku', 1)->where('title', 'term', 'Red');
        $this->assertNull($this->cache->get($key));
        $this->assertSame(1, $this->client->loads);
        $missing = $reader->newQuery()->where('title', 'like', 'Red%');
        $this->assertStringNotContainsString('title.keyword', $missing->toDslJson());
        $this->assertNotNull($this->cache->get($key));
        $loads = $this->client->loads;
        (new QueryBuilder($this->client, $target))->where('other', 'like', 'Blue%');
        $this->assertSame($loads, $this->client->loads);

        // 模拟另一进程写入，旧构建器的本地 revision 不变。
        $this->client->fields['catalog']['title'] = self::TEXT;
        $evict ? $this->cache->forget($key) : $this->cache->increment($key);
        $reader->newQuery()->where('sku', 1);
        $this->assertSame($loads, $this->client->loads);
        $query = $missing->newQuery()->where('sku', 1)
            ->where(fn ($q) => $q->where('title', 'like', 'Red%'))->where('title', 'like', 'Fox%');
        $this->assertSame(2, substr_count($query->toDslJson(), 'title.keyword'));
        $this->assertStringContainsString('title.keyword', $reader->newQuery()->where('title', 'like', 'A%')->toDslJson());
        $this->assertSame($loads + 1, $this->client->loads);
        $this->assertStringNotContainsString('title.keyword', $missing->toDslJson());
    }

    public function test_nested_mapping_conflict_appears_in_a_previously_unmapped_source(): void
    {
        $this->client->fields['catalog']['items'] = ['type' => 'nested', 'properties' => ['title' => self::TEXT]];
        $this->client->fields['next'] = ['items' => ['type' => 'nested']];
        $reader = new QueryBuilder($this->client, 'read_alias');
        $condition = static fn ($q) => $q->where('title', 'like', 'Red%');
        $this->assertStringContainsString('items.title.keyword', $reader->whereNested('items', $condition)->toDslJson());

        $this->client->fields['next']['items']['properties']['title'] = ['type' => 'keyword'];
        $this->cache->increment(QueryCacheManager::indexKey('next'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('items.title');
        $reader->newQuery()->whereNested('items', $condition);
    }

    public function test_conditions_and_groups_share_one_snapshot_but_new_query_rechecks_it(): void
    {
        $reader = new QueryBuilder($this->client, 'read_alias');
        $key = QueryCacheManager::indexKey('catalog');
        $this->cache->forever($key, 42);
        $events = new Dispatcher();
        $this->cache->setEventDispatcher($events);
        $reads = 0;
        $events->listen(CacheHit::class, static function ($event) use (&$reads, $key): void {
            if ($event->key === $key) {
                ++$reads;
            }
        });
        $reader->where('sku', 1)->where(fn ($group) => $group->where('a', 1)->where('b', 2))
            ->where(fn ($group) => $group->where('c', 3))->where('d', 4);
        $this->assertSame(1, $reads);
        $reader->newQuery()->where('a', 1);
        $this->assertSame(2, $reads);
    }

    public function test_write_during_mapping_fetch_cannot_stamp_old_response_with_new_version(): void
    {
        $reader = new QueryBuilder($this->client, 'catalog');
        $this->client->afterRead = function (): void {
            $this->client->fields['catalog']['title'] = self::TEXT;
            $this->cache->increment(QueryCacheManager::indexKey('catalog'));
            $this->client->afterRead = null;
        };
        $reader->where('title', 'like', 'Red%');
        $this->assertStringNotContainsString('title.keyword', $reader->toDslJson());
        $this->assertStringContainsString('title.keyword', $reader->newQuery()->where('title', 'like', 'Red%')->toDslJson());
    }

    public function test_source_version_failure_reads_directly_and_never_publishes_unverified_mapping(): void
    {
        $reader = new QueryBuilder($this->client, 'read_alias');
        $reader->where('title', 'like', 'A%');
        $key = QueryCacheManager::indexKey('catalog');
        $this->cache->forever($key, 'invalid');
        $this->client->fields['catalog']['title'] = self::TEXT;
        $this->assertStringContainsString('title.keyword', $reader->newQuery()->where('title', 'like', 'A%')->toDslJson());
        $loads = $this->client->loads;
        $this->cache->forget($key);
        (new QueryBuilder($this->client, 'read_alias'))->where('title', 'like', 'A%');
        $this->assertSame($loads + 1, $this->client->loads);
    }
}

final class DynamicMappingClient extends FakeEsClient
{
    public array $fields = ['catalog' => ['sku' => ['type' => 'integer']]];
    public int $loads = 0;
    public ?Closure $afterRead = null;

    public function getMapping(array $params): array
    {
        ++$this->loads;
        $result = array_map(static fn ($fields) => ['mappings' => ['properties' => $fields]], $this->fields);
        $this->afterRead?->__invoke();
        return $result;
    }
}
