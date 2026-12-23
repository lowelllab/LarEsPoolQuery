<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class CacheVisibilityTest extends TestCase
{
    private EsClientInterface $client;
    private IndexManager $indices;
    private DocumentManager $docs;
    private string $index;
    private array $created = [];
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $this->index = 'lowell_esqb_test_visibility_' . bin2hex(random_bytes(6));
        config(['elasticsearch.write.visibility' => 'searchable']);
        $this->client = $this->app->make(EsClientInterface::class);
        $this->indices = $this->app->make(IndexManager::class);
        $this->docs = $this->app->make(DocumentManager::class);
        Telemetry::register($this->client, ['observer' => function (array $event): void {
            $this->events[] = $event;
        }]);
        $this->createIndex($this->index);
    }

    private function createIndex(string $name): void
    {
        $this->indices->create($name, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0, 'refresh_interval' => '200ms'],
            'mappings' => ['properties' => ['num' => ['type' => 'integer'], 'until' => ['type' => 'date']]],
        ]);
        $this->created[] = $name;
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse($this->created) as $name) {
                $this->indices->delete($name);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function esQuery(): QueryBuilder
    {
        return (new QueryBuilder($this->client, $this->index, ['cache_enabled' => true]))
            ->orderBy('num')->cacheFullResult()->take(10);
    }

    #[TestWith(['paginate'])]
    #[TestWith(['cursorPaginate'])]
    #[TestWith(['autoPaginate'])]
    public function test_write_after_first_response_cannot_mix_page_versions(string $method): void
    {
        $this->docs->index($this->index, 1, ['num' => 1]);
        $query = $this->esQuery()->withCache();
        $previous = Telemetry::forClient($this->client);
        $calls = [];
        // 确定性地在第一份响应返回后、分页结果写入缓存前完成两次可见写入。
        Telemetry::register($this->client, ['observer' => function (array $event) use (&$calls): void {
            if ($event['type'] !== 'request' || !in_array($event['operation'], ['count', 'search'], true)) {
                return;
            }
            $calls[] = $event['operation'];
            if (count($calls) === 1) {
                $this->docs->index($this->index, 2, ['num' => 2]);
                $this->docs->index($this->index, 3, ['num' => 3]);
            }
        }]);
        try {
            $first = $query->$method(2);
            $this->assertSame([1], array_column($first->items(), 'num'));
            $this->assertSame(1, $first->total());
            $this->assertFalse($first->hasMorePages());
            $this->assertSame(['search'], $calls);
            for ($i = 0; $i < 2; ++$i) {
                $new = $query->$method(2);
                $this->assertSame([1, 2], array_column($new->items(), 'num'));
                $this->assertSame(3, $new->total());
                $this->assertTrue($new->hasMorePages());
                $this->assertSame(['search', 'search'], $calls);
            }
        } finally {
            Telemetry::register($this->client, $previous);
        }
    }

    private function assertWindows(QueryBuilder $query, array $numbers): void
    {
        $this->assertSame($numbers, $query->get()->pluck('num')->all());
        $this->assertSame(array_slice($numbers, 0, 1), (clone $query)->take(1)->get()->pluck('num')->all());
        foreach (['paginate', 'cursorPaginate'] as $method) {
            $page = $query->$method(5, 1);
            $this->assertSame(count($numbers), $page->total());
            $this->assertSame($numbers, array_column($page->items(), 'num'));
        }
    }

    public function test_searchable_writes_are_visible_in_all_cached_windows_after_each_acknowledgement(): void
    {
        $query = $this->esQuery();
        $this->assertWindows($query, []);
        $this->docs->index($this->index, 1, ['num' => 1]);
        $this->assertWindows($query, [1]);
        $this->docs->update($this->index, 1, ['num' => 2]);
        $this->assertWindows($query, [2]);

        $bulk = $this->app->make(BulkManager::class);
        $operations = [
            ['action' => 'index', 'id' => 2, 'document' => ['num' => 3]],
            ['action' => 'index', 'id' => 3, 'document' => ['num' => 4]],
        ];
        foreach ($bulk->executeBatches($this->index, $operations, [], 1) as $offset => $result) {
            $this->assertSame(1, $result['succeeded']);
            $this->assertWindows($query, $offset === 0 ? [2, 3] : [2, 3, 4]);
        }
        $this->docs->updateByQuery($this->index, ['term' => ['num' => 2]], ['num' => 5]);
        $this->assertWindows($query, [3, 4, 5]);
        $this->docs->deleteByQuery($this->index, ['term' => ['num' => 5]]);
        $this->assertWindows($query, [3, 4]);
        $this->docs->delete($this->index, 2);
        $this->assertWindows($query, [4]);
    }

    public function test_lookup_tracks_a_separate_alias_and_its_physical_document(): void
    {
        $alias = $this->index . '_rules';
        $rules = $this->index . '_one';
        $other = $this->index . '_two';
        $this->createIndex($rules);
        $this->createIndex($other);
        $aliases = new AliasManager($this->client);
        $aliases->add($alias, $rules);
        $this->docs->index($rules, 1, ['allowed' => [1]]);
        $this->docs->index($other, 1, ['allowed' => [2]]);
        $this->docs->index($this->index, 1, ['num' => 1]);
        $this->docs->index($this->index, 2, ['num' => 2]);
        $query = $this->esQuery()->whereIn('num', ['index' => $alias, 'id' => '1', 'path' => 'allowed']);
        $this->assertWindows($query, [1]);
        $this->events = [];
        $this->assertWindows($query, [1]);
        $this->assertSame(['hit', 'hit', 'hit', 'hit'], array_column($this->events, 'outcome'));
        $this->docs->update($rules, 1, ['allowed' => [1, 2]]);
        $this->assertWindows($query, [1, 2]);
        $aliases->switchTo($alias, $other);
        $this->assertWindows($query, [2]);
        $this->docs->update($other, 1, ['allowed' => [1]]);
        $this->assertWindows($query, [1]);
    }

    public function test_relative_dates_never_reuse_cached_windows(): void
    {
        $this->docs->index($this->index, '1', ['num' => 1, 'until' => '2099-01-01']);
        $query = $this->esQuery()->where('until', '>=', 'now');
        $this->events = [];
        $this->assertWindows($query, [1]);
        $this->assertWindows($query, [1]);
        $cache = array_filter($this->events, static fn ($event) => $event['type'] === 'cache');
        $this->assertSame(array_fill(0, 8, 'bypass'), array_column($cache, 'outcome'));
        $this->assertSame(array_fill(0, 8, 'relative_time'), array_column($cache, 'reason'));
    }

    public function test_lookup_in_a_collection_post_filter_invalidates_cached_rows_and_totals(): void
    {
        $rules = $this->index . '_rules';
        $this->createIndex($rules);
        $this->docs->index($rules, 1, ['allowed' => [1]]);
        $this->docs->index($this->index, 1, ['num' => 1]);
        $this->docs->index($this->index, 2, ['num' => 2]);
        $query = new class($this->client, $this->index, ['cache_enabled' => true]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['post_filter'] = ['constant_score' => collect([
                    'filter' => (object) ['terms' => collect(['num' => (object) [
                        'index' => $params['index'] . '_rules', 'id' => '1', 'path' => 'allowed',
                    ]])],
                ])];
                return $params;
            }
        };
        $query->orderBy('num')->cacheFullResult()->take(10);
        $this->assertWindows($query, [1]);
        $this->events = [];
        $this->assertWindows($query, [1]);
        $this->assertSame(['hit', 'hit', 'hit', 'hit'], array_column($this->events, 'outcome'));
        $this->docs->update($rules, 1, ['allowed' => [1, 2]]);
        $this->assertWindows($query, [1, 2]);
    }

    public function test_unavailable_cache_does_not_replay_a_write_or_revive_old_results_on_recovery(): void
    {
        $store = new class extends ArrayStore {
            public bool $offline = false;

            public function lock($name, $seconds = 0, $owner = null)
            {
                if ($this->offline) {
                    throw new RuntimeException('Unavailable lock');
                }
                return parent::lock($name, $seconds, $owner);
            }

            public function forget($key)
            {
                if ($this->offline) {
                    throw new RuntimeException('Unavailable delete');
                }
                return parent::forget($key);
            }
        };
        ClientCache::register($this->client, new Repository($store));
        $failed = [];
        ClientCache::onInvalidationFailure($this->client, static function (string $index) use (&$failed): void {
            $failed[] = $index;
            throw new RuntimeException('Failed compensation handler');
        });
        $this->docs->index($this->index, 1, ['num' => 1]);
        $query = $this->esQuery();
        $this->assertWindows($query, [1]);
        $this->events = [];
        $store->offline = true;
        $response = $this->docs->update($this->index, 1, ['num' => 2]);
        $this->assertSame('updated', $response['result']);
        $this->assertSame([$this->index], $failed);
        $this->assertSame(1, count(array_keys(array_column($this->events, 'operation'), 'update', true)));
        $signals = array_filter($this->events, static fn ($event) => $event['operation'] === 'cache.invalidate');
        $this->assertSame(['error', 'pending'], array_column($signals, 'outcome'));
        $this->assertStringNotContainsString($this->index, serialize($signals));
        $this->assertWindows($query, [2]);
        $store->offline = false;
        $this->assertWindows($query, [2]);
        $this->assertWindows($query, [2]);
    }
}
