<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Illuminate\Support\Facades\Cache;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class ScopedQueryTest extends TestCase
{
    private IntegrationIndex $index;
    private EsClientInterface $client;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $this->client = $this->app->make(EsClientInterface::class);
        $this->index = new IntegrationIndex($this->client, 'lowell_esqb_test_scope_' . bin2hex(random_bytes(6)));
        $this->index->recreate();
        $this->index->bulkIndex([
            ['id' => 1, 'group' => 'a', 'status' => 1],
            ['id' => 2, 'group' => 'b', 'status' => 1],
            ['id' => 3, 'group' => 'a', 'status' => 0],
            ['id' => 4, 'group' => 'a', 'status' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->index)) {
                $this->index->delete();
            }
        } finally {
            QueryBuilder::clearMappingCache();
            parent::tearDown();
        }
    }

    public function test_three_values_and_scoped_find_keep_all_constraints(): void
    {
        $query = new QueryBuilder($this->client, $this->index->name());
        $this->assertNull($query->find(999));
        $this->assertSame(['label' => 'a', '_id' => '1'], $query->select('group as label')->find(1)->all());

        $query->whereArray(['id' => [1, 2, 3]], 'filter', 'in');
        $this->assertSame(3, $query->count());
        $this->assertNull($query->find(4));
        $query->where('group', 'term', 'a', 'filter');
        $this->assertNull($query->find(2));
        $this->assertSame(['label' => 'a', '_id' => '3'], $query->find(3)->all());
        $this->assertSame(2, $query->count());
    }

    public function test_alias_filters_also_apply_to_find(): void
    {
        $alias = $this->index->name() . '_a';
        $this->app->make(AliasManager::class)->add($alias, $this->index->name(), [
            'filter' => ['term' => ['group' => 'a']],
        ]);
        $query = new QueryBuilder($this->client, $alias);
        $this->assertNull($query->find(2));
        $this->assertSame('a', $query->find(1)['group']);
    }

    public function test_existing_find_respects_filtered_alias_after_managed_or_external_replacement(): void
    {
        $indices = $this->app->make(IndexManager::class);
        $aliases = $this->app->make(AliasManager::class);
        $filter = ['term' => ['group' => 'a']];
        foreach (['managed', 'external'] as $migration) {
            $name = $this->index->name() . '_' . $migration;
            $indices->create($name, [
                'settings' => ['number_of_replicas' => 0],
                'mappings' => ['properties' => ['group' => ['type' => 'keyword']]],
            ]);
            try {
                $old = new QueryBuilder($this->client, $name);
            } finally {
                if ($migration === 'managed') {
                    $indices->delete($name);
                } else {
                    $this->client->raw()->indices()->delete(['index' => $name]);
                }
            }
            if ($migration === 'managed') {
                $aliases->add($name, $this->index->name(), ['filter' => $filter]);
            } else {
                // 模拟另一进程的迁移，保留本进程旧的物理索引映射。
                $this->client->raw()->indices()->putAlias([
                    'name' => $name, 'index' => $this->index->name(), 'body' => ['filter' => $filter],
                ]);
            }
            $this->assertNull($old->find(2), $migration);
            $this->assertSame(['label' => 'a', '_id' => '1'], $old->find(1, ['group as label'])->all());
            $this->assertNull((new QueryBuilder($this->client, $name))->find(2));

            // 旧对象的缓存也要跟踪别名背后的物理索引。文档移出可见组后不能再命中。
            $id = $migration === 'managed' ? 3 : 4;
            $old->withCache()->where('id', $id);
            $this->assertCount(1, $old->get());
            $this->assertSame(1, $old->paginate(1, 1)->total());
            $this->app->make(DocumentManager::class)->update(
                $this->index->name(), $id, ['group' => 'b'], ['refresh' => true],
            );
            $this->assertCount(0, $old->get());
            $this->assertSame(0, $old->paginate(1, 1)->total());
        }
    }

    public function test_cache_scope_isolates_the_same_request_and_write_invalidates_both_scopes(): void
    {
        $read = function (string $scope): int {
            $query = new QueryBuilder($this->client, $this->index->name(), ['cache_scope' => $scope]);
            return $query->where('id', 1)->withCache()->first()['status'];
        };
        $this->assertSame(1, $read('a'));
        // 绕开包的写后失效，只有第二个作用域会回源读取这次变更。
        $this->client->raw()->update([
            'index' => $this->index->name(), 'id' => '1', 'refresh' => true,
            'body' => ['doc' => ['status' => 2]],
        ]);
        $this->assertSame(2, $read('b'));
        $this->assertSame(1, $read('a'));

        $this->app->make(\Lowell\EsQueryBuilder\Document\DocumentManager::class)
            ->update($this->index->name(), 1, ['status' => 3], ['refresh' => true]);
        $this->assertSame(3, $read('a'));
        $this->assertSame(3, $read('b'));
    }

    public function test_evicting_only_the_physical_version_does_not_resurrect_cached_alias_results(): void
    {
        $index = $this->index->name();
        $alias = $index . '_cached';
        $this->app->make(AliasManager::class)->add($alias, $index);
        Cache::forget('es_index_cache_version:' . $index);
        $query = (new QueryBuilder($this->client, $alias))->withCache()->where('id', 1);
        $read = fn () => [
            $query->get()->first()['status'],
            $query->paginate(1, 1)->items()[0]['status'],
        ];
        $this->assertSame([1, 1], $read());
        $this->app->make(DocumentManager::class)->update($index, 1, ['status' => 2], ['refresh' => true]);
        $this->assertSame([2, 2], $read());
        $this->client->raw()->update([
            'index' => $index, 'id' => '1', 'refresh' => true,
            'body' => ['doc' => ['status' => 3]],
        ]);
        $this->assertSame([2, 2], $read());
        $this->assertTrue(Cache::forget('es_index_cache_version:' . $index));
        $this->assertSame([3, 3], $read());
    }

    public function test_effective_scope_is_shared_by_find_results_and_page_totals(): void
    {
        foreach ([['a', 3], ['b', 1], ['a', 3]] as [$group, $expected]) {
            $query = new class($this->client, $this->index->name(), $group) extends QueryBuilder {
                public function __construct(EsClientInterface $client, string $index, private string $group)
                {
                    parent::__construct($client, $index);
                }

                protected function buildParams(bool $count = false): array
                {
                    $params = parent::buildParams($count);
                    $params['body']['query']['bool']['filter'][] = ['term' => ['group' => $this->group]];
                    return $params;
                }
            };

            $query->withCache()->orderBy('id')->take(10)->cacheFullResult();
            $this->assertSame(array_fill(0, $expected, $group), $query->get()->pluck('group')->all());
            $this->assertNull($query->find($group === 'a' ? 2 : 1));
            $page = $query->paginate(1, 1);
            $this->assertSame($expected, $page->total());
            $this->assertSame($group, $page->items()[0]['group']);
        }
    }
}
