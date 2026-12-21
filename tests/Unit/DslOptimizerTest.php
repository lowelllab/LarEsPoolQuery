<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Query\Optimization\DslOptimizer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DslOptimizerTest extends TestCase
{
    private const EMPTY = ['must' => [], 'should' => [], 'filter' => [], 'must_not' => []];
    private const ZERO = ['term' => ['status' => 0]];
    private const OR = [
        ['term' => ['tag' => 'red']],
        ['term' => ['tag' => 'blue']],
    ];

    private static function request(array $bool): array
    {
        return ['query' => ['bool' => $bool]];
    }

    public function test_empty_query_and_empty_terms_are_distinct_and_valid_data_is_preserved(): void
    {
        $empty = self::request(self::EMPTY);
        $this->assertSame($empty, DslOptimizer::optimize($empty));

        $filters = [
            self::ZERO,
            ['term' => ['status' => '0']],
            ['term' => ['status' => false]],
            ['terms' => ['status' => []]],
        ];
        $original = self::request(['filter' => [...$filters, self::ZERO]] + self::EMPTY);
        $snapshot = $original;
        $result = DslOptimizer::optimize($original);
        $this->assertSame(self::request(['filter' => $filters]), $result);
        $this->assertSame($snapshot, $original);
        $this->assertSame($result, DslOptimizer::optimize($result));
    }

    public function test_deduplication_is_only_for_plain_filters_and_never_changes_should_cardinality(): void
    {
        $plain = [
            ['range' => ['price' => ['gte' => 0]]],
            ['exists' => ['field' => 'status']],
            ['terms' => ['tag' => ['red', 'blue']]],
        ];
        $opaque = [
            ['term' => ['tag' => ['value' => 'red', '_name' => 'tag_red']]],
            ['term' => ['tag' => ['value' => 'blue', 'boost' => 2]]],
            ['terms' => ['tag' => ['index' => 'tags', 'path' => 'allowed', 'id' => '1']]],
            ['script' => ['script' => ['source' => 'true']]],
        ];
        $duplicate = [self::ZERO, self::ZERO];
        $original = self::request([
            'filter' => [...$plain, ...$opaque, ...$plain, ...$opaque],
            'must' => $duplicate,
            'must_not' => $duplicate,
            'should' => $duplicate,
            'minimum_should_match' => 2,
        ]);
        $expected = $original;
        $expected['query']['bool']['filter'] = [...$plain, ...$opaque, ...$opaque];
        $this->assertSame($expected, DslOptimizer::optimize($original, ['merge_exact_terms' => true]));
    }

    public function test_transparent_must_wrappers_collapse_but_scoring_filter_and_negation_do_not(): void
    {
        $child = self::ZERO;
        for ($i = 0; $i < 20; ++$i) {
            $child = ['bool' => ['must' => [$child]] + self::EMPTY];
        }
        $filter = ['bool' => ['filter' => [self::ZERO]]];
        $not = ['bool' => ['must_not' => self::ZERO]];
        $original = self::request(['must' => [$child, $filter, $not], 'filter' => [$filter]]);
        $expected = self::request(['must' => [self::ZERO, $filter, $not], 'filter' => [self::ZERO]]);
        $this->assertSame($expected, DslOptimizer::optimize($original));
    }

    public function test_does_not_walk_script_params_aggregations_or_unknown_or_decorated_query_nodes(): void
    {
        $group = ['bool' => ['must' => [self::ZERO]] + self::EMPTY];
        $children = [
            ['bool' => ['boost' => 2] + $group['bool']],
            ['bool' => ['_name' => 'my_group'] + $group['bool']],
            ['bool' => ['adjust_pure_negative' => false] + $group['bool']],
            ['nested' => ['path' => 'p', 'query' => $group, 'inner_hits' => ['size' => 5]]],
            ['extension' => ['query' => $group]],
            ['match' => ['bool' => ['query' => 'must', 'boost' => 0]]],
        ];
        $body = self::request(['filter' => $children]) + [
            'aggs' => ['test' => ['filter' => $group]],
            'script_fields' => ['v' => ['script' => ['params' => ['query' => $group]]]],
            '_source' => [],
        ];
        $this->assertSame($body, DslOptimizer::optimize($body, ['merge_exact_terms' => true]));
    }

    public function test_merge_is_opt_in_and_only_applies_in_filter_context(): void
    {
        $group = ['bool' => ['should' => self::OR]];
        $body = self::request(['must' => [$group], 'filter' => [$group], 'must_not' => [$group]])
            + ['post_filter' => $group];
        $this->assertSame($body, DslOptimizer::optimize($body));
        $this->assertSame($body, DslOptimizer::optimize($body, ['merge_exact_terms' => 'false']));

        $expected = $body;
        $merged = ['bool' => ['should' => [['terms' => ['tag' => ['red', 'blue']]]]]];
        $expected['post_filter'] = $merged;
        $expected['query']['bool']['filter'] = [$merged];
        $this->assertSame($expected, DslOptimizer::optimize($body, ['merge_exact_terms' => 'true']));
    }

    public function test_nested_properties_keep_separate_witnesses_and_their_explicit_minimum(): void
    {
        $property = static fn (string $name, array $values) => ['nested' => [
            'path' => 'p',
            'query' => ['bool' => [
                'filter' => [['term' => ['p.key' => $name]]],
                'should' => $values,
                'minimum_should_match' => '1',
            ]],
        ]];
        $choices = [
            ['term' => ['p.value' => 0]],
            ['term' => ['p.value' => '0']],
            ['term' => ['p.value' => 0]],
        ];
        $merged = [['terms' => ['p.value' => [0, '0']]]];
        $body = self::request(['filter' => [$property('a', $choices), $property('b', $choices)]]);
        $expected = self::request(['filter' => [$property('a', $merged), $property('b', $merged)]]);
        $this->assertSame($expected, DslOptimizer::optimize($body, ['merge_exact_terms' => true]));
    }

    #[TestWith(['minimum_should_match', 2])]
    #[TestWith(['minimum_should_match', '50%'])]
    #[TestWith(['minimum_should_match', 0])]
    #[TestWith(['must', [self::ZERO]])]
    #[TestWith(['must_not', [self::ZERO]])]
    #[TestWith(['filter', [self::ZERO]])]
    public function test_merge_does_not_guess_the_required_number_of_matches(string $key, mixed $value): void
    {
        $body = self::request(['filter' => [['bool' => ['should' => self::OR, $key => $value]]]]);
        $this->assertSame($body, DslOptimizer::optimize($body, ['merge_exact_terms' => true]));
    }

    public function test_mixed_or_complex_should_terms_remain_unchanged(): void
    {
        foreach ([
            ['term' => ['other' => 'green']],
            ['term' => ['tag' => ['value' => 'green', 'case_insensitive' => true]]],
            ['match' => ['tag' => 'green']],
        ] as $other) {
            $body = self::request(['filter' => [['bool' => ['should' => [...self::OR, $other]]]]]);
            $this->assertSame($body, DslOptimizer::optimize($body, ['merge_exact_terms' => true]));
        }
    }

    public function test_each_rule_can_be_disabled_without_disabling_the_others(): void
    {
        $wrapper = ['bool' => ['must' => [self::ZERO]]];
        $body = self::request(['filter' => [$wrapper, self::ZERO], 'should' => []]);
        $this->assertSame($body, DslOptimizer::optimize($body, ['enabled' => 'false']));
        $this->assertSame(
            self::request(['filter' => [self::ZERO], 'should' => []]),
            DslOptimizer::optimize($body, ['remove_empty_clauses' => 'false']),
        );
        $this->assertSame(
            self::request(['filter' => [self::ZERO, self::ZERO]]),
            DslOptimizer::optimize($body, ['deduplicate_filters' => '0']),
        );
        $this->assertSame(
            self::request(['filter' => [$wrapper, self::ZERO]]),
            DslOptimizer::optimize($body, ['simplify_bool' => false]),
        );
    }
}
