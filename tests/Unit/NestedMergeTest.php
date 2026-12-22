<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\Optimization\DslOptimizer;
use Lowell\EsQueryBuilder\Query\Optimization\NestedTermsMerger;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class NestedMergeTest extends TestCase
{
    private const MERGE = ['merge_nested_terms' => true];

    private static function build(FakeEsClient $client, int $count, array $limits = []): QueryBuilder
    {
        $query = new QueryBuilder($client, 'catalog', [
            'skip_bootstrap' => true,
            'optimization' => self::MERGE + ['complexity' => $limits],
        ]);
        return $query->where(static function ($group) use ($count) {
            foreach (range(1, $count) as $id) {
                $group->whereNested('attrs', static fn ($item) => $item
                    ->where('code', 'term', 'C')->where('opt', 'term', $id), 'should');
            }
        }, boolean: 'filter');
    }

    #[TestWith([10])]
    #[TestWith([100])]
    #[TestWith([500])]
    #[TestWith([1000])]
    public function test_preview_search_and_count_share_a_single_nested_scope(int $count): void
    {
        $query = self::build($client = new FakeEsClient(), $count, ['mode' => 'throw', 'max_nested' => 1]);
        $original = $query->toDslJson(optimized: false);
        $stats = $query->queryStats();
        $this->assertSame($count, $stats['before']['nested_count']);
        $this->assertSame(1, $stats['nested_count']);
        $this->assertSame($count, $stats['terms_values']);
        $this->assertLessThan($stats['dsl_bytes'] / 5, $stats['optimized_bytes']);
        $this->assertSame([], $stats['warnings']);
        $body = json_decode($query->toDslJson(), true);
        $this->assertSame([
            ['term' => ['attrs.code' => 'C']],
            ['terms' => ['attrs.opt' => range(1, $count)]],
        ], $body['query']['bool']['filter'][0]['bool']['should'][0]['nested']['query']['bool']['must']);
        $query->get();
        $query->count();
        $this->assertSame(['search', 'count'], array_column($client->calls, 'method'));
        foreach ($client->calls as $call) {
            $this->assertSame($body, $call['params']['body']);
        }
        $this->assertSame($original, $query->optimizeDsl(false)->toDslJson());
    }

    public function test_merged_terms_count_against_the_configured_budget_before_io(): void
    {
        $query = self::build($client = new FakeEsClient(), 1000, ['mode' => 'throw', 'max_terms_values' => 999]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_terms_values');
        try {
            $query->get();
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    private static function branch(mixed $value, string $code = 'C'): array
    {
        return ['nested' => ['path' => 'attrs', 'query' => ['bool' => [
            'filter' => [['term' => ['attrs.opt' => $value]]],
            'must' => [['term' => ['attrs.code' => $code]]],
        ]]]];
    }

    public function test_merge_is_opt_in_preserves_scalar_types_and_only_changes_unscored_or_groups(): void
    {
        $values = [0, '0', false, 0.0, -0.0, 1];
        $branches = array_map(self::branch(...), [0, 0, '0', false, 0.0, -0.0, 1, '0']);
        $group = ['bool' => ['should' => $branches, 'minimum_should_match' => '1']];
        $body = [
            'query' => ['bool' => ['must' => [$group], 'filter' => [$group, ...$branches], 'must_not' => [$group]]],
            'post_filter' => $group,
        ];
        foreach ([[], ['merge_exact_terms' => true], ['merge_nested_terms' => 'false'], ['enabled' => false] + self::MERGE] as $options) {
            $this->assertSame($body, DslOptimizer::optimize($body, $options));
        }
        $merged = $group;
        $only = self::branch(0);
        $only['nested']['query']['bool']['filter'][0] = ['terms' => ['attrs.opt' => $values]];
        $merged['bool']['should'] = [$only];
        $expected = $body;
        $expected['query']['bool']['filter'][0] = $merged;
        $expected['post_filter'] = $merged;
        $actual = DslOptimizer::optimize($body, self::MERGE);
        $this->assertSame($expected, $actual);
        $this->assertSame($actual, DslOptimizer::optimize($actual, self::MERGE));
    }

    public function test_unknown_or_decorated_branch_prevents_partial_merging(): void
    {
        $last = self::branch(3);
        $nested = $last['nested'];
        foreach ([
            self::branch(3, 'D'),
            self::branch(['value' => 3, 'boost' => 2]),
            self::branch(['value' => 3, '_name' => 'candidate']),
            ['nested' => ['path' => 'other'] + $nested],
            ['nested' => ['inner_hits' => ['size' => 1]] + $nested],
            ['nested' => ['_name' => 'red'] + $nested],
            ['nested' => ['boost' => 1] + $nested],
            ['nested' => ['score_mode' => 'max'] + $nested],
            ['nested' => ['ignore_unmapped' => true] + $nested],
            ['term' => ['attrs.opt' => 3]],
            ['nested' => ['query' => ['bool' => ['must_not' => [['term' => ['attrs.opt' => 3]]]]]] + $nested],
        ] as $extra) {
            $body = ['post_filter' => ['bool' => ['should' => [self::branch(1), self::branch(2), $extra]]]];
            $this->assertSame($body, DslOptimizer::optimize($body, self::MERGE));
        }
    }

    public function test_explicit_thresholds_and_independent_filters_keep_their_original_branches(): void
    {
        $branches = [self::branch(1), self::branch(2)];
        $leaf = ['term' => ['id' => 1]];
        foreach ([
            ['minimum_should_match' => 2], ['minimum_should_match' => 0], ['minimum_should_match' => '50%'],
            ['must' => [$leaf]], ['filter' => [$leaf]], ['must_not' => [$leaf]],
            ['boost' => 1], ['_name' => 'group'],
        ] as $options) {
            $body = ['post_filter' => ['bool' => ['should' => $branches] + $options]];
            $this->assertSame($body, DslOptimizer::optimize($body, self::MERGE));
        }
    }

    public function test_branch_limit_is_checked_before_collapsing_duplicate_values(): void
    {
        $branch = static fn (int $id) => ['nested' => ['path' => 'p', 'query' => ['term' => ['p.id' => $id]]]];
        $children = array_fill(0, 65535, $branch(1));
        $children[] = $branch(2);
        $this->assertSame([['nested' => ['path' => 'p', 'query' => ['terms' => ['p.id' => [1, 2]]]]]],
            NestedTermsMerger::merge($children));
        $children[] = $branch(3);
        $this->assertSame($children, NestedTermsMerger::merge($children));
    }
}
