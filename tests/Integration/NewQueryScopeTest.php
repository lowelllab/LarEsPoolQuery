<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class NewQueryScopeTest extends TestCase
{
    public function test_new_query_preserves_tenant_for_reads_counts_pages_and_mapping_changes(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $index = new IntegrationIndex($client, 'lowell_esqb_test_new_query_' . bin2hex(random_bytes(6)));
        $alias = $index->name() . '_read';
        try {
            $index->recreate();
            $index->bulkIndex([
                ['id' => 1, 'group' => 'a', 'uniqid' => 'ABC-1'],
                ['id' => 2, 'group' => 'b', 'uniqid' => 'ABC-2'],
                ['id' => 3, 'group' => 'a', 'uniqid' => 'XYZ-3'],
            ]);
            $this->app->make(AliasManager::class)->add($alias, $index->name());
            $query = new class($client, $alias, 'a') extends QueryBuilder {
                public function __construct(EsClientInterface $client, string $alias, private readonly string $group)
                {
                    parent::__construct($client, $alias, ['cache_scope' => $group]);
                }

                protected function buildParams(bool $count = false): array
                {
                    $params = parent::buildParams($count);
                    $params['body']['query']['bool']['filter'][] = ['term' => ['group' => $this->group]];
                    return $params;
                }
            };

            $query->where(function (QueryBuilder $group) {
                // 即使宿主在闭包中单独执行查询，也不能脱离原来的租户范围。
                $this->assertNull($group->find(2));
                $group->where('id', 3);
            })->select('group as role');
            $fresh = $query->newQuery()->withCache()->orderBy('id');
            $this->assertNull($fresh->find(2));
            $this->assertSame([1, 3], $fresh->get()->pluck('id')->all());
            $this->assertSame(2, $fresh->count());
            $page = $fresh->paginate(1, 2);
            $this->assertSame(2, $page->total());
            $this->assertSame(3, $page->items()[0]['id']);

            // 目标映射应将前缀查询发往 uniqid.keyword，同时保留子类范围。
            $target = $fresh->newQuery()->from($index->name())->where('uniqid', 'like', 'ABC%');
            $this->assertSame([1], $target->get()->pluck('id')->all());
            $this->assertSame('a', $query->find(3)['role']);
            $this->assertNull($query->find(1));
        } finally {
            $index->delete();
            QueryBuilder::clearMappingCache($index->name());
        }
    }
}
