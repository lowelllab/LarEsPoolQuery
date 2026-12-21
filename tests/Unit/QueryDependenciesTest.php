<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Cache\QueryDependencies;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class QueryDependenciesTest extends TestCase
{
    private static function lookup(string $index): array
    {
        return ['terms' => [
            'tenant' => ['index' => $index, 'path' => 'allowed', 'id' => 0, 'routing' => 'now'],
            'boost' => 1, '_name' => 'scope',
        ]];
    }

    public function test_collects_unique_lookup_indices_in_final_search_and_count_requests(): void
    {
        $requests = [
            'search' => ['index' => 'products', 'body' => [
                'query' => ['nested' => ['path' => 'items', 'query' => ['bool' => [
                    'filter' => self::lookup('permissions'),
                    'must_not' => [['dis_max' => ['queries' => [
                        self::lookup('permissions'), self::lookup('denied'),
                    ]]]],
                ]]]],
                'post_filter' => ['constant_score' => ['filter' => self::lookup('tiers')]],
            ]],
            'count' => ['index' => ['products'], 'body' => [
                'query' => ['function_score' => [
                    'query' => self::lookup('tiers'),
                    'functions' => [['filter' => (object) self::lookup('42'), 'weight' => 2]],
                ]],
            ]],
        ];
        $this->assertSame([
            'indices' => ['permissions', 'denied', 'tiers', '42'], 'bypass' => null,
        ], QueryDependencies::analyze($requests));
    }

    #[TestWith(['daily_*'])]
    #[TestWith(['daily_?'])]
    #[TestWith(['<logs-{now/d}>'])]
    #[TestWith(['one,two'])]
    #[TestWith([['one', 'two']])]
    #[TestWith(['_all'])]
    #[TestWith(['remote:items'])]
    #[TestWith([null])]
    #[TestWith([''])]
    public function test_dynamic_target_in_either_request_disables_the_whole_cache(mixed $target): void
    {
        $requests = [
            'search' => ['index' => 'items', 'body' => ['query' => self::lookup('roles')]],
            'count' => ['index' => $target],
        ];
        $this->assertSame(['indices' => [], 'bypass' => 'dynamic_index'], QueryDependencies::analyze($requests));
    }

    public function test_dynamic_lookup_index_disables_caching_of_a_static_target(): void
    {
        $requests = ['search' => ['index' => 'items', 'body' => ['query' => self::lookup('lists*')]]];
        $this->assertSame('dynamic_index', QueryDependencies::analyze($requests)['bypass']);
    }

    #[TestWith([['body' => ['query' => ['range' => ['at' => ['gte' => 'now']]]]]])]
    #[TestWith([['body' => ['post_filter' => ['bool' => ['filter' => ['range' => ['at' => ['lt' => 'now-1d/d']]]]]]]])]
    #[TestWith([['body' => ['query' => ['distance_feature' => ['field' => 'at', 'origin' => 'now+1h']]]]])]
    #[TestWith([['body' => ['query' => ['query_string' => ['query' => 'at:[* TO now]']]]]])]
    #[TestWith([['body' => ['query' => ['term' => ['day' => 'now/d']]]]])]
    #[TestWith([['body' => ['query' => ['term' => ['day' => ['value' => 'now-1M/M']]]]]])]
    #[TestWith([['body' => ['query' => ['terms' => ['day' => ['2026-01-01', 'now+1d/d']]]]]])]
    #[TestWith([['body' => ['query' => ['match' => ['day' => 'now']]]]])]
    #[TestWith([['body' => ['query' => ['match_phrase' => ['day' => ['query' => 'now/d']]]]]])]
    #[TestWith([['body' => ['query' => ['multi_match' => ['fields' => ['day'], 'query' => 'now/d']]]]])]
    #[TestWith([['q' => 'now']])]
    #[TestWith([['q' => 'at:>=now/d']])]
    public function test_relative_time_in_conditions_or_query_strings_bypasses_cache(array $params): void
    {
        $requests = ['search' => ['index' => 'items'], 'count' => ['index' => 'items'] + $params];
        $this->assertSame('relative_time', QueryDependencies::analyze($requests)['bypass']);
    }

    #[TestWith([['query' => ['function_score' => ['random_score' => []]]]])]
    #[TestWith([['query' => ['function_score' => ['functions' => [['gauss' => ['at' => ['scale' => '1d']]]]]]]])]
    #[TestWith([['query' => ['wrapper' => ['query' => 'base64']]]])]
    #[TestWith([['query' => ['script' => ['script' => ['id' => 'mutable']]]]])]
    #[TestWith([['script_fields' => ['score' => ['script' => ['source' => 'Math.random()']]]]])]
    #[TestWith([['script_fields' => ['score' => ['script' => ['id' => 'mutable']]]]])]
    #[TestWith([['sort' => [['_script' => ['script' => 'Math.random()']]]]])]
    #[TestWith([['runtime_mappings' => ['price' => ['type' => 'long']]]])]
    public function test_untracked_expressions_bypass_cache(array $body): void
    {
        $requests = ['search' => ['index' => 'items', 'body' => $body]];
        $this->assertSame('dynamic_query', QueryDependencies::analyze($requests)['bypass']);
    }

    public function test_literals_field_names_and_script_parameters_do_not_create_dependencies(): void
    {
        $requests = ['search' => ['index' => 'now', 'q' => 'now:blue', 'body' => [
            'query' => ['bool' => ['filter' => [
                ['term' => ['script' => 'now-playing']],
                ['range' => ['now' => ['gte' => '2026-06-01||/d']]],
                ['terms' => ['index' => range(0, 10000)]],
                ['terms' => ['terms' => ['nowhere', 'literal', 'index']]],
                ['match' => ['updated' => 'buy now']],
                ['query_string' => ['query' => 'snow nowavailable']],
            ]]],
            'aggs' => ['query' => ['terms' => ['field' => 'now']]],
            'script_fields' => ['now' => ['script' => [
                'source' => "doc['price'].value * params.rate",
                'params' => ['query' => self::lookup('unrelated'), 'rate' => 2],
            ]]],
            'sort' => [['now' => ['order' => 'asc']]],
            'search_after' => ['now'],
        ]]];
        $this->assertSame(['indices' => [], 'bypass' => null], QueryDependencies::analyze($requests));
    }
}
