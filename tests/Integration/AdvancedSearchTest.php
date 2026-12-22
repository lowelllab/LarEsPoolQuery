<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\Capabilities;
use Lowell\EsQueryBuilder\Advanced\EsFeature;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Advanced\QueryLanguages;
use Lowell\EsQueryBuilder\Advanced\UnsupportedFeatureException;
use Lowell\EsQueryBuilder\Advanced\VectorSearch;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class AdvancedSearchTest extends TestCase
{
    private EsClientInterface $client;
    private IndexManager $indices;
    private string $version;
    private ?string $created = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing');
        }
        $this->client = $this->app->make(EsClientInterface::class);
        $this->indices = $this->app->make(IndexManager::class);
        $this->version = $this->client->info()['version']['number'];
    }

    protected function tearDown(): void
    {
        try {
            if ($this->created !== null) {
                $this->indices->delete($this->created);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function dataset(bool $vector = false, ?string $inference = null): string
    {
        $index = 'lowell_esqb_test_advanced_' . bin2hex(random_bytes(7));
        $properties = ['sku' => ['type' => 'keyword'], 'price' => ['type' => 'integer']];
        if ($vector) {
            $properties['embedding'] = ['type' => 'dense_vector', 'dims' => 4];
            if (version_compare($this->version, '8.4.0', '>=')) {
                $properties['embedding'] += ['index' => true, 'similarity' => 'cosine'];
            }
        }
        if ($inference !== null) {
            $properties['description'] = ['type' => 'semantic_text', 'inference_id' => $inference];
        }
        $this->indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => $properties],
        ]);
        $this->created = $index;

        $docs = [];
        foreach (['A', 'B', 'C', 'D'] as $i => $sku) {
            $doc = ['sku' => $sku, 'price' => [10, 20, 20, 30][$i]];
            if ($vector && $i < 3) {
                $doc['embedding'] = [[1, 0, 0, 0], [0.9, 0.1, 0, 0], [0, 1, 0, 0]][$i];
            }
            if ($inference !== null) {
                $doc['description'] = ['red sofa', 'blue couch', 'oak desk', 'wood table'][$i];
            }
            $docs[] = ['id' => $sku, 'document' => $doc];
        }
        $result = $this->app->make(BulkManager::class)->indexMany($index, $docs, ['refresh' => true]);
        $this->assertSame(4, $result['succeeded'], json_encode($result['items']));
        return $index;
    }

    public function test_pit_is_a_stable_snapshot_during_writes_and_does_not_mutate_the_builder(): void
    {
        $index = $this->dataset();
        $builder = (new QueryBuilder($this->client, $index))->where('price', '>=', 10)
            ->orderBy('price')->select('sku as code')->withCache();
        $this->assertTrue($builder->capabilities()->supports('point_in_time'));
        $before = $builder->toSql();
        $iterator = $builder->pitIterator(1);
        $this->assertSame('A', $iterator->current()['code']);
        $docs = $this->app->make(DocumentManager::class);
        $docs->delete($index, 'D');
        $docs->create($index, 'E', ['sku' => 'E', 'price' => 40], ['refresh' => true]);
        $snapshot = iterator_to_array($iterator);
        $this->assertSame('A', $snapshot[0]['code']);
        $this->assertEqualsCanonicalizing(['B', 'C'], [$snapshot[1]['code'], $snapshot[2]['code']]);
        $this->assertSame('D', $snapshot[3]['code']);
        $this->assertCount(2, $snapshot[1]['_sort']);
        $this->assertSame($before, $builder->toSql());
        $this->assertEqualsCanonicalizing(['A', 'B', 'C', 'E'], array_column(iterator_to_array($builder->pitIterator(3)), '_id'));
        $legacy = (new EsQueryBuilderIntegrated($this->client, $index))->orderBy('sku')->take(2);
        $this->assertSame(['A', 'B'], array_column(iterator_to_array($legacy->pitIterator(1)), 'sku'));
        $hits = $this->app->make(PointInTime::class)->iterate($index, ['query' => ['term' => ['sku' => 'E']]]);
        $this->assertSame('E', iterator_to_array($hits)[0]['_source']['sku']);
    }

    public function test_wrapped_boolean_filters_have_the_same_semantics_in_pit_and_vector_search(): void
    {
        $index = $this->dataset(vector: true);
        $pit = $this->app->make(PointInTime::class);
        $vectors = $this->app->make(VectorSearch::class);
        $bool = [
            'filter' => ['term' => ['price' => 20]],
            'should' => ['term' => ['sku' => 'C']],
        ];
        $run = [
            'pit' => fn ($clause) => iterator_to_array($pit->iterate($index, [
                'post_filter' => $clause, 'sort' => ['sku'],
            ], 1)),
            'vector' => fn ($clause) => $vectors->exact($index, 'embedding', [1, 0, 0, 0], 4, $clause)['hits']['hits'],
        ];
        foreach ($run as $method => $search) {
            $filter = ['constant_score' => ['filter' => ['bool' => $bool]]];
            try {
                $search($filter);
                $this->fail("Implicit minimum_should_match accepted in {$method}.");
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString('minimum_should_match', $error->getMessage());
            }
            foreach ([0 => ['B', 'C'], 1 => ['C']] as $minimum => $expected) {
                $filter['constant_score']['filter']['bool']['minimum_should_match'] = $minimum;
                $this->assertSame($expected, array_column($search($filter), '_id'));
            }
        }
    }

    public function test_sql_binds_parameters_reads_every_page_and_can_close_an_unfinished_cursor(): void
    {
        $index = $this->dataset();
        $queries = $this->app->make(QueryLanguages::class);
        $query = 'SELECT sku, price FROM "' . $index . '" WHERE price >= ? ORDER BY sku';
        $page = $queries->sql($query, [20], 1);
        $this->assertSame([['B', 20]], $page['rows']);
        $this->assertTrue($queries->closeSqlCursor($page['cursor'])['succeeded']);
        $this->assertSame([['B', 20], ['C', 20], ['D', 30]], iterator_to_array($queries->sqlRows($query, [20], 1)));
    }

    public function test_exact_vector_scores_and_filtered_candidate_search_or_explicit_rejection(): void
    {
        $index = $this->dataset(vector: true);
        $vectors = $this->app->make(VectorSearch::class);
        $vector = [1.0, 0.0, 0.0, 0.0];
        $exact = $vectors->exact($index, 'embedding', $vector, 4);
        $this->assertSame(['A', 'B', 'C'], array_column($exact['hits']['hits'], '_id'));
        $this->assertEqualsWithDelta(2.0, $exact['hits']['hits'][0]['_score'], 0.001);
        $filter = ['range' => ['price' => ['gte' => 20]]];
        $exact = $vectors->exact($index, 'embedding', $vector, 1, $filter);
        $this->assertSame(['B'], array_column($exact['hits']['hits'], '_id'));
        $supported = version_compare($this->version, '8.4.0', '>=');
        $this->assertSame($supported, $this->app->make(CapabilitiesInterface::class)->supports('knn_search'));
        if (!$supported) {
            $this->expectException(UnsupportedFeatureException::class);
        }
        $knn = $vectors->knn($index, 'embedding', $vector, 1, 10, $filter);
        $this->assertSame(['B'], array_column($knn['hits']['hits'], '_id'));
    }

    public function test_esql_and_fork_are_checked_against_the_actual_server(): void
    {
        $queries = $this->app->make(QueryLanguages::class);
        $caps = $this->app->make(CapabilitiesInterface::class);
        $supported = version_compare($this->version, '8.11.0', '>=');
        $this->assertSame($supported, $caps->supports(EsFeature::ESQL));
        $this->assertSame(version_compare($this->version, '9.1.0', '>='), $caps->supports('esql_fork'));
        if (!$supported) {
            $this->expectException(UnsupportedFeatureException::class);
            $queries->esql('ROW n = 1');
            return;
        }
        $index = $this->dataset();
        $response = $queries->esql('FROM ' . $index . ' | WHERE price >= ? | KEEP sku | SORT sku | LIMIT 3', [20]);
        $this->assertSame([['B'], ['C'], ['D']], $response['values']);
        if (!$caps->supports(EsFeature::ESQL_FORK)) {
            $this->expectException(UnsupportedFeatureException::class);
        }
        $fork = $queries->esqlFork($index, ['WHERE price < 20 | LIMIT 1', 'WHERE price > 20 | LIMIT 1']);
        $names = array_column($fork['columns'], 'name');
        $this->assertContains('_fork', $names);
        $this->assertEqualsCanonicalizing(['A', 'D'], array_column($fork['values'], array_search('sku', $names, true)));
    }

    public function test_semantic_search_requires_a_configured_inference_endpoint(): void
    {
        $enabled = new Capabilities($this->client, ['semantic_search' => true]);
        $this->assertSame(version_compare($this->version, '8.15.0', '>='), $enabled->supports('semantic_search'));
        $inference = getenv('ES_TEST_INFERENCE_ID');
        if (getenv('ES_REQUIRE_INFERENCE') === '1') {
            $this->assertNotEmpty($inference, 'The inference endpoint is required for this job.');
            $this->assertTrue($enabled->supports('semantic_search'), 'Semantic search is unavailable.');
        }
        if (!$inference || !$enabled->supports('semantic_search')) {
            $this->expectException(UnsupportedFeatureException::class);
            (new VectorSearch($this->client, new Capabilities($this->client)))
                ->semantic('products', 'description', 'sofa');
            return;
        }
        $index = $this->dataset(inference: $inference);
        $vectors = new VectorSearch($this->client, $enabled);
        $this->assertNotEmpty($vectors->semantic($index, 'description', 'sofa', 2)['hits']['hits']);
        $response = $vectors->semantic($index, 'description', 'sofa', 2, [
            'term' => ['sku' => 'A'],
        ]);
        $this->assertSame(['A'], array_column($response['hits']['hits'], '_id'));
    }
}
