<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class QueryOptimizationTest extends TestCase
{
    private EsClientInterface $client;
    private string $index;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $this->client = $this->app->make(EsClientInterface::class);
        $name = 'lowell_esqb_test_opt_' . bin2hex(random_bytes(6));
        $keyword = ['type' => 'keyword'];
        $text = ['type' => 'text', 'fields' => ['keyword' => $keyword]];
        $this->app->make(IndexManager::class)->create($name, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'id' => ['type' => 'integer'],
                'title' => ['type' => 'text'],
                'status' => ['type' => 'integer'],
                'product_param' => ['type' => 'nested', 'properties' => ['name_cn' => $text, 'value_cn' => $text]],
                'variants' => ['type' => 'nested', 'properties' => [
                    'sku' => $keyword,
                    'specs' => ['type' => 'nested', 'properties' => ['key' => $keyword, 'val' => $keyword]],
                ]],
            ]],
        ]);
        $this->index = $name;
        $attr = static fn ($key, $value) => ['name_cn' => $key, 'value_cn' => $value];
        $variant = static fn ($sku, $size) => ['sku' => $sku, 'specs' => [['key' => 'size', 'val' => $size]]];
        $wood = $attr('material', 'wood');
        $rows = [];
        foreach ([
            1 => [$attr('color', 'v001'), $wood],
            2 => [$attr('color', 'v002'), $attr('material', 'plastic')],
            3 => [$attr('color', 'v888'), $attr('material', 'v001'), $wood],
            4 => [$attr('color', 'v002'), $attr('color', 'v999'), $wood],
            5 => [$wood],
        ] as $id => $attributes) {
            $rows[] = ['id' => $id, 'document' => [
                'id' => $id, 'title' => $id === 1 ? 'chair chair' : 'wooden chair', 'status' => 1,
                'product_param' => $attributes,
                'variants' => match ($id) {
                    1 => [$variant('A', 'L')],
                    2 => [$variant('A', 'S'), $variant('B', 'L')],
                    default => [],
                },
            ]];
        }
        $result = $this->app->make(BulkManager::class)->indexMany($name, $rows, ['refresh' => true]);
        $this->assertSame(count($rows), $result['succeeded']);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->index)) {
                $this->app->make(IndexManager::class)->delete($this->index);
            }
        } finally {
            QueryBuilder::clearMappingCache();
            parent::tearDown();
        }
    }

    private function esQuery(bool $merge = false): QueryBuilder
    {
        return new EsQueryBuilderIntegrated($this->client, $this->index, [
            'optimization' => ['merge_exact_terms' => $merge],
        ]);
    }

    private function ids(QueryBuilder $query): array
    {
        return (clone $query)->orderBy('id')->get()->pluck('id')->all();
    }

    public function test_factory_reuses_info_without_skipping_mapping_health_or_query_guards(): void
    {
        $previous = Telemetry::forClient($this->client);
        $calls = [];
        Telemetry::register($this->client, ['observer' => static function (array $event) use (&$calls): void {
            if ($event['type'] === 'request') {
                $calls[] = $event['operation'];
            }
        }]);
        try {
            $query = $this->esQuery();
            $this->assertSame([1, 2, 3, 4, 5], $this->ids($query->withCache()));
            $this->assertSame(['info', 'getMapping', 'search'], $calls);
            $calls = [];
            $this->assertSame([1, 2, 3, 4, 5], $this->ids($this->esQuery()->withCache()));
            $this->assertSame([], $calls);
            $this->assertSame(5, $this->esQuery()->paginate(2, 1)->total());
            $this->assertSame(['count', 'search'], $calls);
            $calls = [];
            $this->assertTrue($query->checkESHealth());
            $this->assertTrue($this->esQuery()->getHealth());
            $this->assertSame(['info'], $calls);
            $calls = [];
            $this->assertSame([1, 2], array_column($this->esQuery()->orderBy('id')->simplePaginate(2)->items(), 'id'));
            $this->assertSame(['search'], $calls);
        } finally {
            Telemetry::register($this->client, $previous);
        }
    }

    public function test_nested_metrics_match_the_executed_search_count_and_each_pit_page(): void
    {
        $query = $this->esQuery()->whereAttributes(['color' => ['v001', 'v002'], 'material' => ['wood']])
            ->orderBy('id')->withCache();
        $previous = Telemetry::forClient($this->client);
        $events = [];
        Telemetry::register($this->client, [
            'dsl_metrics' => true,
            'observer' => static function (array $event) use (&$events): void {
                if ($event['type'] === 'request' && in_array($event['operation'], ['search', 'count'], true)) {
                    $events[] = $event;
                }
            },
        ]);
        try {
            $stats = $query->queryStats();
            $this->assertSame([1, 4], $query->get()->pluck('id')->all());
            $this->assertSame([1, 4], $query->get()->pluck('id')->all());
            $this->assertSame(2, $query->count());
            $this->assertSame([1, 4], array_column(iterator_to_array($query->pitIterator(1)), 'id'));
            $this->assertSame(['search', 'count', 'search', 'search', 'search'], array_column($events, 'operation'));
            $this->assertSame($stats['optimized_bytes'], $events[0]['dsl_bytes']);
            $this->assertGreaterThan($events[0]['dsl_bytes'], $events[2]['dsl_bytes']);
            $this->assertSame([2, 2, 2, 2, 2], array_column($events, 'nested_count'));
            $this->assertSame(array_fill(0, 5, $stats['max_depth']), array_column($events, 'max_depth'));
            $this->assertStringNotContainsString($this->index, serialize($events));
        } finally {
            Telemetry::register($this->client, $previous);
        }
    }

    public function test_terms_limits_cover_nested_and_top_level_values_before_pagination(): void
    {
        $build = fn (int $total) => (new QueryBuilder($this->client, $this->index, [
            'optimization' => ['complexity' => [
                'mode' => 'throw', 'max_terms_values' => 3, 'max_total_terms_values' => $total,
            ]],
        ]))->whereIn('id', [1, 3, 4])->whereAttributes(['color' => ['v001', 'v002']])->orderBy('id');
        $query = $build(5);
        $this->assertSame(3, $query->queryStats()['max_terms_values']);
        $this->assertSame(5, $query->queryStats()['terms_values']);
        $this->assertSame([1, 4], array_column($query->simplePaginate(2, 1)->items(), 'id'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_total_terms_values exceeded (5 > 4)');
        $build(4)->paginate(2, 1);
    }

    public function test_one_hundred_possible_values_use_one_nested_clause_and_keep_the_same_hits(): void
    {
        $values = array_map(static fn ($n) => sprintf('v%03d', $n), range(1, 100));
        $original = $this->esQuery()->optimizeDsl(false);
        foreach ($values as $value) {
            $original->whereNested('product_param', static fn ($q) => $q
                ->where('name_cn.keyword', 'term', 'color', 'filter')
                ->where('value_cn.keyword', 'term', $value, 'filter'), 'should');
        }
        $original->minimumShouldMatch(1);
        $compact = $this->esQuery()->whereAttributes(['color' => $values]);
        $before = $original->queryStats();
        $after = $compact->queryStats();
        $this->assertSame(100, $before['nested_count']);
        $this->assertSame(1, $after['nested_count']);
        $this->assertSame(1, $after['terms_count']);
        $this->assertSame(100, $after['terms_values']);
        $this->assertLessThan($before['optimized_bytes'] / 10, $after['optimized_bytes']);
        $this->assertSame([1, 2, 4], $this->ids($original));
        $this->assertSame($this->ids($original), $this->ids($compact));
        $this->assertSame(3, $compact->count());
    }

    public function test_attribute_pairing_negation_and_multi_level_nested_queries(): void
    {
        $both = $this->esQuery()->whereAttributes(['color' => ['v001', 'v002'], 'material' => ['wood']]);
        $this->assertSame(2, $both->queryStats()['nested_count']);
        $this->assertSame([1, 4], $this->ids($both));
        $this->assertSame([1, 4], $this->ids((clone $both)->optimizeDsl(false)));
        $this->assertSame(2, $both->withCache()->paginate(1, 1)->total());
        $this->assertNull($both->find(3));
        $this->assertSame(4, $both->find(4)['id']);

        $exclude = $this->esQuery()->whereNestedIn(
            'product_param', ['name_cn.keyword' => 'color'], 'value_cn.keyword', ['v002'], 'must_not'
        );
        $this->assertSame([1, 3, 5], $this->ids($exclude));
        foreach (['specs', 'variants.specs'] as $path) {
            $query = $this->esQuery()->whereNested('variants', static fn ($q) => $q
                ->where('sku', 'term', 'A', 'filter')
                ->whereAttributes(['size' => ['L']], $path, 'key', 'val'), 'filter');
            $this->assertSame([1], $this->ids($query));
        }
        $this->assertSame([1, 3, 4, 5], $this->ids($this->esQuery()->whereNested(
            'product_param', static fn ($q) => $q->whereMultiMatch('wood', ['value_cn^2'])
        )));
        $this->assertSame([1, 3, 4, 5], $this->ids($this->esQuery()->whereNested(
            'product_param', static fn ($q) => $q->whereQueryString('wood', ['product_param.value_cn'])
        )));
    }

    public function test_filter_rewrites_preserve_scoring_sort_order_and_aggregations(): void
    {
        $query = $this->esQuery(true)
            ->where(fn ($g) => $g->where(fn ($q) => $q->where('title', 'match', 'chair')))
            ->where('status', 'term', 1, 'filter')
            ->where('status', 'term', 1, 'filter')
            ->whereNested('product_param', static fn ($n) => $n
                ->where('name_cn.keyword', 'term', 'color', 'filter')
                ->orWhere('value_cn.keyword', 'term', 'v001')
                ->orWhere('value_cn.keyword', 'term', 'v002')
                ->minimumShouldMatch(1), 'filter');
        $stats = $query->queryStats();
        $this->assertSame(0, $stats['before']['terms_count']);
        $this->assertSame(1, $stats['terms_count']);
        $this->assertLessThan($stats['before']['bool_count'], $stats['bool_count']);
        $fetch = function (bool $optimized) use ($query) {
            $body = json_decode($query->toDslJson(optimized: $optimized), true, 512, JSON_THROW_ON_ERROR);
            $body['sort'] = [['_score' => 'desc'], ['id' => 'asc']];
            $body['aggs'] = ['sum_id' => ['sum' => ['field' => 'id']]];
            $response = $this->client->search(['index' => $this->index, 'body' => $body]);
            return [array_column($response['hits']['hits'], '_id'), array_column($response['hits']['hits'], '_score'),
                $response['aggregations']['sum_id']['value']];
        };
        $before = $fetch(false);
        $this->assertSame(['1', '2', '4'], $before[0]);
        $this->assertGreaterThan(0, $before[1][0]);
        $this->assertEquals(7, $before[2]);
        $this->assertSame($before, $fetch(true));
    }
}
