<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Illuminate\Support\Collection;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class ResultCacheScopeTest extends TestCase
{
    public function test_cached_get_slices_and_pages_respect_the_current_field_policy(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $client = $this->app->make(EsClientInterface::class);
        $name = 'lowell_esqb_test_result_scope_' . bin2hex(random_bytes(6));
        $index = new IntegrationIndex($client, $name);
        try {
            $index->recreate();
            $index->bulkIndex([['id' => 1, 'cost' => 100], ['id' => 2, 'cost' => 200]]);
            $base = new QueryBuilder($client, $name);
            $role = new class($client, $name) extends QueryBuilder {
                public bool $showCost = false;
                public bool $scoped = false;

                protected function processResults(array $response): Collection
                {
                    $rows = parent::processResults($response);
                    return $this->showCost ? $rows : $rows->map(fn ($row) => array_diff_key($row, ['cost' => true]));
                }

                protected function resultCacheScope(): ?string
                {
                    return $this->scoped ? ($this->showCost ? 'admin-v1' : 'reader-v1') : null;
                }
            };
            $base->withCache()->orderBy('id');
            $role->withCache()->orderBy('id');
            $this->assertSame(100, (clone $base)->take(1)->get()->first()['cost']);
            $this->assertSame(200, $base->paginate(1, 2)->items()[0]['cost']);
            $this->assertCount(2, (clone $base)->take(2)->cacheFullResult()->get());

            foreach ([false, true] as $scoped) {
                $role->scoped = $scoped;
                foreach ([false, true, false] as $showCost) {
                    $role->showCost = $showCost;
                    // find 也应遵守同一字段策略，覆盖无条件 GET 和带条件的 ID 搜索。
                    $fresh = $role->newQuery();
                    $this->assertSame($showCost ? 100 : null, $fresh->find(1)['cost'] ?? null);
                    $this->assertSame($showCost ? 100 : null, $fresh->where('id', 1)->find(1)['cost'] ?? null);
                    $first = (clone $role)->take(1)->get()->first();
                    $full = (clone $role)->take(2)->cacheFullResult()->get();
                    $slice = (clone $role)->skip(1)->take(1)->get()->first();
                    $page = $role->paginate(1, 2)->items()[0];
                    $this->assertSame([1, 2, 2], [$first['id'], $slice['id'], $page['id']]);
                    $this->assertSame($showCost ? [100, 200] : [null, null], $full->pluck('cost')->all());
                    $this->assertSame($showCost ? 100 : null, $first['cost'] ?? null);
                    $this->assertSame($showCost ? 200 : null, $slice['cost'] ?? null);
                    $this->assertSame($showCost ? 200 : null, $page['cost'] ?? null);
                }
            }
        } finally {
            $index->delete();
            QueryBuilder::clearMappingCache($name);
        }
    }
}
