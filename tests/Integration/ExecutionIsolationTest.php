<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class ExecutionIsolationTest extends TestCase
{
    private IntegrationIndex $index;
    private QueryBuilder $query;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $this->index = new IntegrationIndex($client, 'lowell_esqb_test_execution_' . bin2hex(random_bytes(6)));
        $this->index->recreate();
        $this->index->bulkIndex([
            ['id' => 1, 'group' => 'a', 'status' => 1, 'optional' => 9],
            ['id' => 2, 'group' => 'a', 'status' => 1],
            ['id' => 3, 'group' => 'b', 'status' => 1],
            ['id' => 4, 'group' => 'c', 'status' => 0],
        ]);
        $this->query = (new QueryBuilder($client, $this->index->name()))->where('status', 1)->orderBy('id');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->index)) {
                $this->index->delete();
                QueryBuilder::clearMappingCache($this->index->name());
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_total_is_independent_of_user_aliases_across_repeated_aggregates_and_pages(): void
    {
        $query = $this->query->withCache()->select('id as item');
        $before = $query->toDslJson();
        $this->assertSame(1, $query->aggregate('value_count', 'optional', 'total')->first()['total']['value']);
        $this->assertSame(3, $query->count());
        $page = $query->paginate(5, 1);
        $this->assertSame(3, $page->total());
        $this->assertSame([1, 2, 3], array_column($page->items(), 'item'));
        $this->assertSame(1, $query->count('optional'));
        $this->assertSame(3, (int) $query->aggregate('max', 'id', 'max_id')->first()['max_id']['value']);
        $this->assertSame($before, $query->toDslJson());
        $this->assertSame(3, $query->paginate(5, 1)->total());
        $this->assertSame(2, $query->distinct('group')->count());
        $this->assertSame(3, $query->aggregate('value_count', 'id', 'total')->first()['total']['value']);
        $this->assertSame(2, $query->paginate(5, 1)->total());
        $this->assertCount(2, $query->get());
    }

    public function test_first_and_get_columns_are_temporary_even_with_cache_and_cursor(): void
    {
        $query = $this->query->withCache()->take(2)->searchAfter([1])->select('id as item');
        $this->assertSame('a', $query->first(['group as category'])['category']);
        $this->assertSame([1, 1], $query->get(['status'])->pluck('status')->all());
        $this->assertSame(3, $query->count('id'));
        $this->assertSame([2, 3], $query->get()->pluck('item')->all());
        $this->assertSame(2, $query->getLimit());
    }

    public function test_empty_allowlist_cannot_reuse_a_warm_full_document_or_reset_the_projection(): void
    {
        $client = $this->app->make(EsClientInterface::class);
        $empty = array_intersect(['group'], ['id']);
        foreach ([QueryBuilder::class, EsQueryBuilderIntegrated::class] as $class) {
            $query = (new $class($client, $this->index->name()))->orderBy('id')->withCache();
            $this->assertSame(9, $query->get()->first()['optional']);
            $query->select('id as item');
            foreach ([
                'get' => [$empty], 'first' => [$empty], 'find' => [1, $empty],
                'paginate' => [2, 1, $empty], 'cursorPaginate' => [2, 1, $empty],
                'simplePaginate' => [2, 1, $empty], 'select' => [$empty],
            ] as $method => $args) {
                try {
                    $query->$method(...$args);
                    $this->fail("Empty columns accepted in {$method}.");
                } catch (InvalidArgumentException $error) {
                    $this->assertStringContainsString('select', $error->getMessage());
                }
            }
            foreach ([false, true, true] as $cache) {
                $row = $query->withCache($cache)->get()->first();
                $this->assertSame(1, $row['item']);
                $this->assertArrayNotHasKey('optional', $row);
                $this->assertArrayNotHasKey('group', $row);
            }
            $this->assertSame(9, $query->select('*')->first()['optional']);
        }
    }

    public function test_metrics_and_distinct_page_counts_respect_the_final_post_filter(): void
    {
        $query = new class($this->app->make(EsClientInterface::class), $this->index->name()) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['post_filter'] = ['term' => ['group' => 'a']];
                return $params;
            }
        };
        $query->where('status', 1)->withCache();
        $this->assertSame(2, $query->count());
        $this->assertSame(2, $query->count('id'));
        $this->assertSame(3, (int) $query->aggregate('sum', 'id', 'total')->first()['total']['value']);
        $this->assertSame(1, $query->distinct('group')->count());
        $this->assertSame(1, $query->paginate(5, 1)->total());
        $this->assertCount(1, $query->get());
    }

    public function test_script_values_survive_search_find_and_cached_pagination_but_do_not_affect_counts(): void
    {
        $query = $this->query->withCache()
            ->addScriptField('item', ['source' => "doc['id'].value * 2"]);
        $this->assertSame([2], $query->first()['_fields']['item']);
        $query->select('id as item');
        $first = $query->first();
        $this->assertSame(1, $first['item']);
        $this->assertSame([2], $first['_fields']['item']);
        $this->assertSame([4], $query->find(2)['_fields']['item']);
        $this->assertSame(3, $query->count());
        $this->assertSame(1, $query->count('optional'));
        for ($i = 0; $i < 2; ++$i) {
            $page = $query->paginate(2, 2);
            $this->assertSame(3, $page->total());
            $this->assertSame([6], $page->items()[0]['_fields']['item']);
        }
        $this->assertSame(2, $query->distinct('group')->count());
    }
}
