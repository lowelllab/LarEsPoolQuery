<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class QueryProjectionIsolationTest extends TestCase
{
    private const VISIBLE = [
        'id' => 1, 'name' => 'apple', 'true' => 'yes', 'false' => 'no', 'name,price' => 'literal',
    ];

    private EsClientInterface $client;
    private IntegrationIndex $index;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $this->client = $this->app->make(EsClientInterface::class);
        $this->index = new IntegrationIndex($this->client, 'lowell_esqb_test_projection_' . bin2hex(random_bytes(6)));
        $this->index->recreate();
        $this->index->bulkIndex([
            self::VISIBLE + ['price' => 123, 'other' => 'hidden'],
            ['id' => 2, 'name' => 'pear', 'price' => 456, 'other' => 'another'],
        ]);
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

    public function test_literal_field_names_have_the_same_meaning_in_find_search_cache_and_pit(): void
    {
        foreach (['true', 'false', 'name,price'] as $field) {
            $query = (new QueryBuilder($this->client, $this->index->name()))->select($field);
            $expected = [$field => self::VISIBLE[$field]];
            // 在排序和过滤前调用 find，以覆盖物理索引上可以使用实时 GET 的入口。
            $this->assertProjection($expected, $query->find(1)->all(), "find {$field}");
            $query->orderBy('id')->withCache();
            $this->assertProjection($expected, $query->get()->first(), "get {$field}");
            $this->assertProjection($expected, $query->get()->first(), "cached get {$field}");
            $this->assertProjection($expected, iterator_to_array($query->pitIterator(1))[0], "PIT {$field}");
        }
    }

    public function test_host_exclusions_and_disabled_source_survive_selection_across_read_paths(): void
    {
        $query = new class($this->client, $this->index->name()) extends QueryBuilder {
            public bool $disableSource = false;

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['_source'] = $this->disableSource ? false : ['excludes' => ['price', 'other']];
                return $params;
            }
        };
        $query->orderBy('id')->withCache()->cacheFullResult();
        // 先用相同的列预热普通查询，宿主限制变化后不能复用之前的宽结果。
        $plain = (new QueryBuilder($this->client, $this->index->name()))->orderBy('id')->withCache()->cacheFullResult();
        $this->assertSame(123, $plain->select('name', 'price')->get()->first()['price']);
        foreach ([
            [false, ['name', 'price'], ['name' => 'apple']],
            [false, ['name as title', 'price as amount'], ['title' => 'apple']],
            [false, ['*'], self::VISIBLE],
            [true, ['name', 'price'], []],
            [true, ['*'], []],
        ] as [$disabled, $columns, $expected]) {
            $query->disableSource = $disabled;
            $query->select($columns);
            $this->assertProjection($expected, $query->first(), 'first');
            $this->assertProjection($expected, $query->find(1)->all(), 'find');
            $this->assertProjection($expected, $query->get()->first(), 'get');
            $this->assertProjection($expected, $query->get()->first(), 'cached get');
            $page = $query->paginate(1, 1);
            $this->assertSame(2, $page->total());
            $this->assertProjection($expected, $page->items()[0], 'paginate');
            $this->assertProjection($expected, $query->paginate(1, 1)->items()[0], 'cached paginate');
            $this->assertProjection($expected, $query->simplePaginate(1, 1)->items()[0], 'simplePaginate');
            $this->assertProjection($expected, $query->cursorPaginate(1, 1)->items()[0], 'cursorPaginate');
            $this->assertProjection($expected, $query->scrollPaginate(2)->items()[0], 'scrollPaginate');
            $this->assertProjection($expected, iterator_to_array($query->pitIterator(1, strict: true))[0], 'strict PIT');
        }
        $this->assertSame(2, $query->count());
        $this->assertEquals(3, $query->aggregate('sum', 'id', 'total')->first()['total']['value']);
    }

    public function test_allow_lists_intersect_and_url_exclusions_keep_their_csv_semantics(): void
    {
        $query = new class($this->client, $this->index->name()) extends QueryBuilder {
            public array $allowed = ['name', 'price'];
            public array|string $excluded = [];

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['_source'] = ['includes' => $this->allowed];
                $params['_source_excludes'] = $this->excluded;
                return $params;
            }
        };
        $query->withCache()->orderBy('id')->select('name', 'other', 'price');
        $this->assertProjection(['name' => 'apple', 'price' => 123], $query->first(), 'initial allow list');
        $query->allowed = ['other', 'price', 'name', 'id'];
        foreach (['price,other', ['price,other'], ['price', 'other']] as $excluded) {
            $query->excluded = $excluded;
            $this->assertProjection(['name' => 'apple'], $query->first(), 'URL exclusion');
            $this->assertProjection(['name' => 'apple'], $query->find(1)->all(), 'filtered ID search');
        }
        $query->allowed = ['true', 'false'];
        $this->assertProjection([], $query->first(), 'empty intersection');
        $this->assertProjection([], iterator_to_array($query->pitIterator(1, strict: true))[0], 'empty PIT intersection');
    }

    public function test_conflicting_query_string_is_rejected_before_any_search_count_or_aggregate_request(): void
    {
        $query = new class($this->client, $this->index->name(), ['throw_exceptions' => false]) extends QueryBuilder {
            public bool $conflict = false;

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                if ($this->conflict) {
                    $params['q'] = 'id:[1 TO 2]';
                }
                return $params;
            }
        };
        $query->where('id', 'term', 1, 'filter')->orderBy('id')->withCache();
        $requests = [];
        Telemetry::register($this->client, ['observer' => static function (array $event) use (&$requests): void {
            if ($event['type'] === 'request') {
                $requests[] = $event['operation'];
            }
        }]);
        $this->assertSame([1], $query->get()->pluck('id')->all());
        $this->assertContains('search', $requests);
        $requests = [];
        $query->conflict = true;
        foreach ([
            'get' => fn () => $query->get(),
            'find' => fn () => $query->find(1),
            'count' => fn () => $query->count(),
            'aggregate' => fn () => $query->aggregate('sum', 'id', 'total'),
            'paginate' => fn () => $query->paginate(1, 1),
            'simplePaginate' => fn () => $query->simplePaginate(1, 1),
            'cursorPaginate' => fn () => $query->cursorPaginate(1, 1),
            'scrollPaginate' => fn () => $query->scrollPaginate(2),
            'PIT' => fn () => iterator_to_array($query->pitIterator(1)),
        ] as $method => $read) {
            try {
                $read();
                $this->fail("Conflicting q and body.query accepted by {$method}.");
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString('body.query', $error->getMessage(), $method);
                $this->assertSame([], $requests, $method);
            }
        }
    }

    private function assertProjection(array $expected, array $row, string $method): void
    {
        $this->assertSame('1', $row['_id'], $method);
        unset($row['_id'], $row['_sort'], $row['sort']);
        ksort($expected);
        ksort($row);
        $this->assertSame($expected, $row, $method);
    }
}
