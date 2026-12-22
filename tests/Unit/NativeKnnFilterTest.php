<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\ExportGuard;
use Lowell\EsQueryBuilder\Query\Optimization\DslOptimizer;
use Lowell\EsQueryBuilder\Query\Optimization\QueryComplexityAnalyzer;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Query\QueryValidator;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class NativeKnnFilterTest extends TestCase
{
    private const VECTOR = ['field' => 'embedding', 'query_vector' => [1, 0], 'k' => 2, 'num_candidates' => 5];

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_ambiguous_should_is_rejected_in_a_single_filter_or_a_later_list_item(bool $list): void
    {
        $client = new FakeEsClient();
        $filter = (object) ['bool' => [
            'filter' => ['term' => ['tenant' => 'A']],
            'should' => ['terms' => ['color' => ['blue', 'yellow']]],
        ]];
        $clause = ['knn' => self::VECTOR + ['filter' => $list ? [['match_all' => (object) []], $filter] : $filter]];
        $query = new QueryBuilder($client, 'items', ['skip_bootstrap' => true]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum_should_match');
        try {
            $query->whereDisMax([$clause])->get();
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_terms_budgets_cover_each_filter_and_the_total_without_counting_vector_coordinates(): void
    {
        $client = new FakeEsClient();
        $query = new QueryBuilder($client, 'items', [
            'skip_bootstrap' => true,
            'optimization' => ['complexity' => ['mode' => 'throw', 'max_terms_values' => 2, 'max_total_terms_values' => 4]],
        ]);
        $query->whereDisMax([['knn' => self::VECTOR + ['filter' => [
            ['terms' => ['filter' => [1, 2]]],
            ['constant_score' => ['filter' => ['terms' => ['region' => ['A', 'B', 'C']]]]],
        ]]]]);
        $stats = $query->queryStats();
        $this->assertSame(5, $stats['before']['terms_values']);
        $this->assertSame(5, $stats['terms_values']);
        $this->assertSame(3, $stats['max_terms_values']);
        $this->assertSame(3, $stats['leaf_count']);
        $this->assertSame(['max_terms_values exceeded (3 > 2)', 'max_total_terms_values exceeded (5 > 4)'], $stats['warnings']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_total_terms_values');
        try {
            $query->get();
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_post_filter_traversal_ignores_script_arguments_and_business_fields(): void
    {
        $payload = ['knn' => ['filter' => ['bool' => [
            'must' => ['term' => ['tenant' => 'A']],
            'should' => ['terms' => ['color' => ['blue', 'yellow']]],
        ]]]];
        $body = [
            'query' => ['knn' => self::VECTOR],
            'post_filter' => ['knn' => self::VECTOR + ['filter' => [
                ['term' => ['filter' => 'A']],
                ['script' => ['script' => ['source' => 'true', 'params' => $payload]]],
                ['bool' => ['should' => [['term' => ['knn' => 1]], ['term' => ['knn' => 2]]]]],
            ]]],
        ];
        QueryValidator::assertQueryBooleans($body['post_filter'], 'post_filter');
        $optimized = DslOptimizer::optimize($body, ['merge_exact_terms' => true]);
        $this->assertSame($body, $optimized);
        $stats = QueryComplexityAnalyzer::analyze($body, $optimized);
        $this->assertSame(1, $stats['bool_count']);
        $this->assertSame(0, $stats['terms_values']);
        $this->assertSame(3, $stats['term_count']);
        $this->assertSame(6, $stats['leaf_count']);
        $this->assertSame(3, $stats['max_depth']);
    }

    public function test_knn_remains_uncacheable_and_ineligible_for_strict_pit(): void
    {
        $client = new FakeEsClient();
        $query = new QueryBuilder($client, 'items', ['skip_bootstrap' => true]);
        $query->whereDisMax([['knn' => self::VECTOR + ['filter' => ['term' => ['tenant' => 'A']]]]])->withCache();
        $query->get();
        $query->get();
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('dynamic query');
        ExportGuard::fixedBody('items', $client->calls[0]['params']['body']);
    }
}
