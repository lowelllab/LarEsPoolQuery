<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ConditionSemanticsTest extends TestCase
{
    private function esQuery(): QueryBuilder
    {
        return new QueryBuilder(new FakeEsClient(), 'test_index');
    }

    #[TestWith(['name_cn', 'match', 'Blue Chair'])]
    #[TestWith(['uniqid', 'term', 'ABC-102'])]
    #[TestWith(['status', 'term', 0])]
    public function test_inequalities_negate_the_same_predicate_as_equality(string $field, string $type, mixed $value): void
    {
        $query = $this->esQuery()->where($field, $value)->where($field, '!=', $value)->where($field, '<>', $value);
        $positive = [$type => [$field => $value]];
        $negative = ['bool' => ['must_not' => $positive]];
        $must = json_decode($query->toDslJson(optimized: false), true)['query']['bool']['must'];
        $this->assertSame([$positive, $negative, $negative], $must);
    }

    public function test_match_uses_the_search_analyzer_unless_explicitly_overridden(): void
    {
        $options = ['query' => 'Blue Chair', 'analyzer' => 'standard', 'operator' => 'and'];
        $query = $this->esQuery()->where('name_cn', 'match', 'Blue Chair')->where('name_cn', 'match', $options);
        $must = json_decode($query->toDslJson(), true)['query']['bool']['must'];
        $this->assertSame(['match' => ['name_cn' => 'Blue Chair']], $must[0]);
        $this->assertSame(['match' => ['name_cn' => $options]], $must[1]);
    }

    public function test_terms_use_dense_lists_and_preserve_values_and_types(): void
    {
        $query = $this->esQuery()
            ->whereIn('status', array_filter([0, 1, 2]))
            ->whereNotIn('uniqid', ['first' => 0, 'second' => '0', 'third' => false])
            ->whereArray(['status' => [3 => 1, 8 => 2]], 'filter', 'in');
        $bool = json_decode($query->toDslJson(), true)['query']['bool'];
        $this->assertSame([1, 2], $bool['must'][0]['terms']['status']);
        $this->assertSame([0, '0', false], $bool['must'][1]['bool']['must_not']['terms']['uniqid']);
        $this->assertSame([1, 2], $bool['filter'][0]['terms']['status']);
        $this->assertSame(7, $query->queryStats()['terms_values']);
    }

    public function test_iterators_with_repeated_keys_are_materialized_once_by_value(): void
    {
        $values = static function () {
            yield 'id' => 1;
            yield 'id' => 2;
        };
        $query = $this->esQuery()->where('status', 'in', $values())
            ->whereArray(['status' => $values()], 'filter', 'not in');
        $dsl = $query->toDslJson();
        $bool = json_decode($dsl, true)['query']['bool'];
        $this->assertSame([1, 2], $bool['must'][0]['terms']['status']);
        $this->assertSame([1, 2], $bool['filter'][0]['bool']['must_not']['terms']['status']);
        $this->assertSame(4, $query->queryStats()['terms_values']);
        $this->assertSame($dsl, $query->toDslJson());
    }

    public function test_explicit_terms_lookup_remains_an_object_without_inflating_candidate_counts(): void
    {
        $lookup = ['index' => 'lookup', 'id' => '7', 'path' => 'items', 'routing' => 'a'];
        $query = $this->esQuery()->whereIn('status', $lookup);
        $this->assertSame($lookup, json_decode($query->toDslJson(), true)['query']['bool']['must'][0]['terms']['status']);
        $this->assertSame(0, $query->queryStats()['terms_values']);
        $query = $this->esQuery()->where('status', 'not in', new \ArrayIterator($lookup));
        $condition = json_decode($query->toDslJson(), true)['query']['bool']['must'][0];
        $this->assertSame($lookup, $condition['bool']['must_not']['terms']['status']);
    }

    #[TestWith([1])]
    #[TestWith([null])]
    #[TestWith([[]])]
    #[TestWith([[null]])]
    #[TestWith([[[1, 2]]])]
    #[TestWith([[INF]])]
    #[TestWith([['index' => 'lookup', 'id' => 1]])]
    #[TestWith([['index' => 'lookup', 'id' => false, 'path' => 'items']])]
    #[TestWith([['index' => 'lookup', 'id' => 1, 'path' => 'items', 'routing' => ' ']])]
    #[TestWith([['index' => 'lookup', 'id' => 1, 'path' => 'items', 'unknown' => 1]])]
    public function test_invalid_terms_fail_before_a_condition_is_added(mixed $value): void
    {
        $query = $this->esQuery()->where('status', 1);
        $before = $query->toDslJson();
        foreach (['in', 'not in'] as $operator) {
            try {
                $query->where('status', $operator, $value);
                $this->fail('Invalid terms should have been rejected.');
            } catch (InvalidArgumentException) {
                $this->assertSame($before, $query->toDslJson());
            }
        }
    }

    public function test_an_empty_iterator_cannot_make_a_negated_filter_match_everything(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->esQuery()->where('status', 'not in', new \EmptyIterator());
    }

    public function test_rejected_where_array_does_not_leave_earlier_conditions_in_a_reused_query(): void
    {
        $query = $this->esQuery()->where('status', 1);
        $before = $query->toDslJson();
        try {
            $query->whereArray(['uniqid' => ['abc'], 'status' => []], 'filter', 'in');
            $this->fail('Empty terms should have been rejected.');
        } catch (InvalidArgumentException) {
            $this->assertSame($before, $query->toDslJson());
        }
    }
}
