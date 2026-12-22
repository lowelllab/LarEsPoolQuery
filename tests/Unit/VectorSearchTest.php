<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\EsFeature;
use Lowell\EsQueryBuilder\Advanced\VectorSearch;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VectorSearchTest extends TestCase
{
    private const RESPONSE = [
        'timed_out' => false,
        '_shards' => ['failed' => 0],
        'hits' => ['hits' => [
            ['_index' => 'catalog_v1', '_id' => '42', '_score' => 0.9, '_source' => ['sku' => 'A']],
            ['_index' => 'catalog_v1', '_id' => '43', '_score' => 0],
        ]],
    ];
    private const TENANT = ['term' => ['tenant' => 2]];

    private function search(FakeEsClient $client, EsFeature $feature): VectorSearch
    {
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->once())->method('assertSupports')->with($feature);
        return new VectorSearch($client, $capabilities);
    }

    public function test_knn_applies_filters_before_candidate_selection_and_preserves_scores(): void
    {
        $client = new FakeEsClient(searchResponse: self::RESPONSE);
        $filters = [self::TENANT, ['range' => ['price' => ['gte' => 20]]]];
        $vectors = $this->search($client, EsFeature::KNN_SEARCH);
        $response = $vectors->knn('catalog', 'sku.embedding', [0.25, -1], 2, 2, $filters);

        $this->assertSame(self::RESPONSE, $response);
        $this->assertSame([['method' => 'search', 'params' => [
            'index' => 'catalog',
            'allow_partial_search_results' => false,
            'body' => ['size' => 2, 'knn' => [
                'field' => 'sku.embedding', 'query_vector' => [0.25, -1],
                'k' => 2, 'num_candidates' => 2, 'filter' => $filters,
            ]],
        ]]], $client->calls);
    }

    public function test_exact_scores_only_documents_with_vectors_and_keeps_both_script_arguments_as_data(): void
    {
        $client = new FakeEsClient(searchResponse: self::RESPONSE);
        $vectors = $this->search($client, EsFeature::VECTOR_SCRIPT_SCORE);
        $this->assertSame(self::RESPONSE, $vectors->exact('catalog', '商品.vec', [1, 0], 5, self::TENANT));
        $this->assertSame([
            'size' => 5,
            'query' => ['script_score' => [
                'query' => ['bool' => ['filter' => [self::TENANT, ['exists' => ['field' => '商品.vec']]]]],
                'script' => [
                    'lang' => 'painless',
                    'source' => 'cosineSimilarity(params.query_vector, params.field) + 1.0',
                    'params' => ['query_vector' => [1, 0], 'field' => '商品.vec'],
                ],
            ]],
        ], $client->calls[0]['params']['body']);
    }

    public function test_semantic_scores_the_text_and_preserves_a_grouped_filter(): void
    {
        $client = new FakeEsClient(searchResponse: self::RESPONSE);
        $filter = ['bool' => [
            'filter' => self::TENANT, 'should' => [['term' => ['active' => true]]], 'minimum_should_match' => 1,
        ]];
        $vectors = $this->search($client, EsFeature::SEMANTIC_SEARCH);
        $this->assertSame(self::RESPONSE, $vectors->semantic('catalog', 'description', '沙发 OR 椅子', 3, $filter));
        $this->assertSame([
            'size' => 3,
            'query' => ['bool' => [
                'must' => [['semantic' => ['field' => 'description', 'query' => '沙发 OR 椅子']]],
                'filter' => [$filter],
            ]],
        ], $client->calls[0]['params']['body']);
    }

    public function test_unfiltered_queries_and_empty_results(): void
    {
        $client = new FakeEsClient();
        $vectors = new VectorSearch($client, $this->createStub(CapabilitiesInterface::class));
        $this->assertSame([], $vectors->knn('catalog', 'vec', [0, 0], 10, 10000)['hits']['hits']);
        $vectors->exact('catalog', 'vec', [1, 0]);
        $vectors->semantic('catalog', 'text', 'chair');
        $this->assertArrayNotHasKey('filter', $client->calls[0]['params']['body']['knn']);
        $this->assertSame([['exists' => ['field' => 'vec']]],
            $client->calls[1]['params']['body']['query']['script_score']['query']['bool']['filter']);
        $this->assertSame(['semantic' => ['field' => 'text', 'query' => 'chair']],
            $client->calls[2]['params']['body']['query']);
    }

    public static function invalidQueries(): iterable
    {
        foreach ([[], ['x' => 1], [1 => 0], [1, null], [false], ['1'], [[1]], [NAN], [INF], [-INF],
            [PHP_FLOAT_MAX], array_fill(0, 4097, 1)] as $vector) {
            yield ['knn', ['catalog', 'vec', $vector]];
        }
        yield ['exact', ['catalog', 'vec', [0, 0.0]]];
        yield ['exact', ['catalog', 'vec', [1], 0]];
        yield ['knn', ['catalog', 'vec', [1], 0, 10]];
        yield ['knn', ['catalog', 'vec', [1], 10, 9]];
        yield ['knn', ['catalog', 'vec', [1], 1, 10001]];
        yield ['knn', ['catalog*', 'vec', [1]]];
        yield ['exact', ['catalog', "vec') + 1", [1]]];
        yield ['semantic', ['catalog', 'text.*', 'chair']];
        yield ['semantic', ['catalog', '', 'chair']];
        yield ['semantic', ['catalog', 'text', '   ']];
        yield ['semantic', ['catalog', 'text', 'chair', 0]];

        $ambiguous = ['bool' => ['filter' => self::TENANT, 'should' => self::TENANT]];
        yield ['knn', ['catalog', 'vec', [1], 2, 5, ['constant_score' => ['filter' => $ambiguous]]]];
        yield ['semantic', ['catalog', 'text', 'chair', 2, ['function_score' => [
            'functions' => [['filter' => $ambiguous, 'weight' => 1]],
        ]]]];
        foreach ([
            ['term' => []], ['tenant' => 2], [self::TENANT, null], [self::TENANT, []],
            self::TENANT + ['exists' => ['field' => 'price']], ['bool' => ['must' => []]],
            ['query' => self::TENANT], ['bool' => ['must' => self::TENANT, 'shold' => self::TENANT]],
            ['bool' => ['minimum_should_match' => 1]], ['nested' => ['path' => 'items']],
            ['nested' => ['query' => self::TENANT]],
            $ambiguous, ['bool' => ['must_not' => [$ambiguous]]],
            ['nested' => ['path' => 'items', 'query' => $ambiguous]],
            ['nested' => ['path' => 'items', 'query' => ['constant_score' => ['filter' => $ambiguous]]]],
        ] as $filter) {
            yield ['exact', ['catalog', 'vec', [1], 2, $filter]];
        }
    }

    #[DataProvider('invalidQueries')]
    public function test_invalid_inputs_fail_before_any_cluster_io(string $method, array $args): void
    {
        $client = new FakeEsClient();
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->never())->method('assertSupports');
        $this->expectException(InvalidArgumentException::class);
        try {
            (new VectorSearch($client, $capabilities))->$method(...$args);
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_unsupported_features_do_not_fall_back_to_a_different_query(): void
    {
        $client = new FakeEsClient();
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->once())->method('assertSupports')->with(EsFeature::KNN_SEARCH)
            ->willThrowException(new RuntimeException('Unsupported KNN'));
        $this->expectExceptionMessage('Unsupported KNN');
        try {
            (new VectorSearch($client, $capabilities))->knn('catalog', 'vec', [1]);
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    #[TestWith([['error' => ['reason' => 'rejected']]])]
    #[TestWith([['timed_out' => true]])]
    #[TestWith([['terminated_early' => true]])]
    #[TestWith([['is_partial' => true]])]
    #[TestWith([['_clusters' => ['partial' => 1]]])]
    #[TestWith([['_shards' => ['failed' => 1]]])]
    #[TestWith([['_shards' => ['failures' => [['reason' => 'bad dimensions']]]]])]
    #[TestWith([['hits' => []]])]
    #[TestWith([['hits' => ['hits' => [['_id' => 1]]]]])]
    #[TestWith([['hits' => ['hits' => [['_score' => INF]]]]])]
    #[TestWith([['hits' => ['hits' => [['_score' => -1]]]]])]
    public function test_failed_incomplete_and_unscored_results_are_not_returned(array $overrides): void
    {
        $client = new FakeEsClient(searchResponse: $overrides + self::RESPONSE);
        $this->expectException(RuntimeException::class);
        $this->search($client, EsFeature::KNN_SEARCH)->knn('catalog', 'vec', [1]);
    }
}
