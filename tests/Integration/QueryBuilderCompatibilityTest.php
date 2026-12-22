<?php

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;

class QueryBuilderCompatibilityTest extends TestCase
{
    public function test_both_entries_return_the_same_real_hits_and_can_exchange_cursors(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing');
        }

        $client = $this->app->make(EsClientInterface::class);
        $index = new IntegrationIndex($client, 'lowell_esqb_test_compat_' . bin2hex(random_bytes(5)));
        try {
            $index->recreate();
            $index->bulkIndex([
                ['id' => 1, 'uniqid' => 'P-001', 'status' => 1],
                ['id' => 2, 'uniqid' => 'P-002', 'status' => 0],
                ['id' => 3, 'uniqid' => 'P-003', 'status' => 1],
                ['id' => 4, 'uniqid' => 'Q-004', 'status' => 1],
                ['id' => 5, 'uniqid' => 'P-005', 'status' => 1],
            ]);

            $configure = static fn (QueryBuilder $query) => $query
                ->select('uniqid as sku')
                ->where('status', 1)
                ->where('uniqid', 'like', 'P-%')
                ->orderBy('id');
            $legacy = $configure(new EsQueryBuilderIntegrated($client, $index->name()));
            $current = $configure(new QueryBuilder($client, $index->name(), ['max_result_window' => 2]));
            $this->assertSame($legacy->toSql(), $current->toSql());

            $first = $legacy->paginate(2, 1);
            $this->assertSame(3, $first->total());
            $this->assertSame(['P-001', 'P-003'], array_column($first->items(), 'sku'));
            $this->assertSame([3], $first->last_sort);
            $this->assertSame($first->items(), $current->take(2)->get()->all());

            $last = $current->searchAfter($first->last_sort)->get();
            $this->assertSame(['P-005'], $last->pluck('sku')->all());
            $this->assertSame(['5'], $last->pluck('_id')->all());
            $this->assertSame($last->all(), $current->paginate(2, 2)->items());

            $iterator = new SearchAfterIterator($current);
            $iterator->rewind();
            $this->assertSame($last->all(), $iterator->current()->all());
            $iterator->next();
            $this->assertFalse($iterator->valid());

            $iterator = new SearchAfterIterator((clone $current)->clearSearchAfter());
            $iterator->rewind();
            $this->assertSame($first->items(), $iterator->current()->all());
            $iterator->next();
            $this->assertSame($last->all(), $iterator->current()->all());
            $iterator->next();
            $this->assertFalse($iterator->valid());
            $this->assertSame($last->all(), $current->get()->all());

            // 先预热完整结果缓存，再换入口按游标取最后一页。
            $legacy->withCache()->cacheFullResult()->take(3)->get();
            $this->assertSame($last->all(), $current->withCache()->get()->all());
        } finally {
            $index->delete();
            QueryBuilder::clearMappingCache($index->name());
        }
    }
}
