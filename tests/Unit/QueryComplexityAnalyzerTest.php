<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use JsonException;
use Lowell\EsQueryBuilder\Query\Optimization\QueryComplexityAnalyzer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class QueryComplexityAnalyzerTest extends TestCase
{
    public function test_counts_only_real_clauses_and_preserves_shorthand_negation(): void
    {
        $body = [
            'query' => ['bool' => [
                'must' => ['term' => ['nested' => ['value' => '蓝色', 'boost' => 2]]],
                'filter' => [[
                    'nested' => ['path' => 'attributes', 'query' => ['bool' => [
                        'must_not' => ['terms' => ['attributes.value' => [0, false, '蓝色']]],
                        'filter' => [['term' => ['attributes.name' => '颜色']]],
                    ]]],
                ]],
                'should' => [
                    ['dis_max' => ['queries' => [
                        ['match' => ['bool' => ['query' => 'secret']]],
                        ['exists' => ['field' => 'term']],
                    ]]],
                    ['custom' => ['bool' => ['must' => ['term' => ['id' => 1]]]]],
                ],
                'minimum_should_match' => 1,
            ]],
            'post_filter' => ['terms' => ['region' => ['index' => 'other', 'id' => 1, 'path' => 'items']]],
            'aggs' => ['nested' => ['terms' => ['field' => 'status']]],
            'sort' => [['items.name' => ['nested' => ['path' => 'items']]]],
            'script_fields' => ['query' => ['script' => ['params' => ['bool' => ['term' => 1]]]]],
        ];

        $stats = QueryComplexityAnalyzer::analyze($body, $body);
        $this->assertSame(2, $stats['bool_count']);
        $this->assertSame(1, $stats['nested_count']);
        $this->assertSame(2, $stats['term_count']);
        $this->assertSame(2, $stats['terms_count']);
        $this->assertSame(3, $stats['terms_values']);
        $this->assertSame(7, $stats['leaf_count']);
        $this->assertSame(4, $stats['max_depth']);
        $this->assertSame(strlen(json_encode($body, JSON_THROW_ON_ERROR)), $stats['dsl_bytes']);
        $this->assertSame($stats['dsl_bytes'], $stats['optimized_bytes']);
        $this->assertSame([], $stats['warnings']);
    }

    public function test_limits_apply_after_optimization_and_exclude_query_values(): void
    {
        $original = ['query' => ['bool' => ['should' => [
            ['term' => ['private_field' => 'secret']],
            ['term' => ['private_field' => 'other']],
        ]]]];
        $optimized = ['query' => ['terms' => ['private_field' => ['secret', 'other']]]];
        $size = strlen(json_encode($optimized, JSON_THROW_ON_ERROR));
        $exact = ['max_depth' => 1, 'max_nested' => 0, 'max_clauses' => '1', 'max_dsl_bytes' => (string) $size];
        $stats = QueryComplexityAnalyzer::analyze($original, $optimized, $exact);
        $this->assertSame(2, $stats['before']['leaf_count']);
        $this->assertSame(1, $stats['leaf_count']);
        $this->assertSame(1, $stats['max_depth']);
        $this->assertSame(2, $stats['terms_values']);
        $this->assertSame($size, $stats['optimized_bytes']);
        $this->assertGreaterThan($size, $stats['dsl_bytes']);
        $this->assertSame([], $stats['warnings']);

        $limits = ['mode' => 'throw', 'max_depth' => 0, 'max_clauses' => '0', 'max_dsl_bytes' => $size - 1];
        $stats = QueryComplexityAnalyzer::analyze($original, $optimized, $limits);
        $this->assertSame([
            'max_depth exceeded (1 > 0)',
            'max_clauses exceeded (1 > 0)',
            sprintf('max_dsl_bytes exceeded (%d > %d)', $size, $size - 1),
        ], $stats['warnings']);
        $this->assertStringNotContainsString('secret', json_encode($stats, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('private_field', json_encode($stats, JSON_THROW_ON_ERROR));
    }

    public function test_disabled_checks_still_allow_explicit_analysis_and_large_terms_count_as_one_leaf(): void
    {
        $body = ['query' => ['nested' => ['path' => 'a', 'query' => [
            'terms' => ['a.id' => range(1, 10000), 'boost' => 2],
        ]]]];
        $disabled = ['enabled' => 'false', 'max_nested' => 0];
        $this->assertFalse(QueryComplexityAnalyzer::hasLimits([]));
        $this->assertFalse(QueryComplexityAnalyzer::hasLimits(['max_nested' => null, 'max_depth' => '']));
        $this->assertFalse(QueryComplexityAnalyzer::hasLimits($disabled));
        $this->assertTrue(QueryComplexityAnalyzer::hasLimits(['max_nested' => '0']));
        $stats = QueryComplexityAnalyzer::analyze($body, $body, $disabled);
        $this->assertSame(10000, $stats['terms_values']);
        $this->assertSame(1, $stats['leaf_count']);
        $this->assertSame([], $stats['warnings']);
        $stats = QueryComplexityAnalyzer::analyze($body, $body, ['max_nested' => 0]);
        $this->assertSame(['max_nested exceeded (1 > 0)'], $stats['warnings']);
    }

    public function test_compound_queries_descend_only_into_query_positions(): void
    {
        $body = ['query' => ['function_score' => [
            'query' => ['constant_score' => ['filter' => ['term' => ['active' => 1]]]],
            'functions' => [
                ['filter' => ['term' => ['region' => 1]], 'weight' => 2],
                ['script_score' => ['script' => ['params' => ['query' => ['term' => ['id' => 7]]]]]],
            ],
        ]]];
        $stats = QueryComplexityAnalyzer::analyze($body, $body);
        $this->assertSame(2, $stats['term_count']);
        $this->assertSame(2, $stats['leaf_count']);
        $this->assertSame(3, $stats['max_depth']);
    }

    public function test_terms_limits_count_each_literal_list_and_their_total_including_post_filter(): void
    {
        $body = [
            'query' => ['bool' => ['filter' => [
                ['terms' => ['a' => ['private', 'private', 'other'], 'boost' => 2]],
                ['terms' => ['b' => ['index' => 'items', 'id' => '1', 'path' => 'tags']]],
            ]]],
            'post_filter' => ['nested' => ['path' => 'c', 'query' => ['terms' => ['c.d' => [1, 2]]]]],
            'aggs' => ['groups' => ['terms' => ['include' => range(1, 20)]]],
        ];
        $stats = QueryComplexityAnalyzer::analyze($body, $body, [
            'max_terms_values' => '3', 'max_total_terms_values' => 5,
        ]);
        $this->assertSame(3, $stats['max_terms_values']);
        $this->assertSame(5, $stats['terms_values']);
        $this->assertSame([], $stats['warnings']);
        $this->assertSame([
            'max_terms_values exceeded (3 > 2)', 'max_total_terms_values exceeded (5 > 4)',
        ], QueryComplexityAnalyzer::analyze($body, $body, [
            'max_terms_values' => 2, 'max_total_terms_values' => '4',
        ])['warnings']);
    }

    public function test_no_query_or_empty_bool_has_no_leaf_conditions(): void
    {
        $body = ['query' => ['bool' => ['must' => [], 'filter' => [], 'should' => [], 'must_not' => []]]];
        $stats = QueryComplexityAnalyzer::analyze([], $body);
        $this->assertSame(0, $stats['before']['max_depth']);
        $this->assertSame(1, $stats['max_depth']);
        $this->assertSame(0, $stats['leaf_count']);
    }

    #[TestWith([['max_depth' => -1]])]
    #[TestWith([['max_terms_values' => true]])]
    #[TestWith([['max_total_terms_values' => '-1']])]
    #[TestWith([['max_clauses' => false]])]
    #[TestWith([['max_nested' => 1.1]])]
    #[TestWith([['max_dsl_bytes' => '1k']])]
    #[TestWith([['enabled' => 'ture']])]
    #[TestWith([['mode' => 'ignore']])]
    public function test_rejects_invalid_limits(array $limits): void
    {
        $this->expectException(InvalidArgumentException::class);
        QueryComplexityAnalyzer::hasLimits($limits);
    }

    public function test_invalid_encoding_fails_instead_of_reporting_zero_bytes(): void
    {
        $this->expectException(JsonException::class);
        QueryComplexityAnalyzer::analyze([], ['query' => ['term' => ['name' => "\xB1"]]]);
    }
}
