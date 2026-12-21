<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ConditionInputTest extends TestCase
{
    private function esQuery(FakeEsClient $client): QueryBuilder
    {
        $query = new QueryBuilder($client, 'products', ['skip_bootstrap' => true, 'throw_exceptions' => false]);
        return $query->loadFieldMapping(['products' => ['mappings' => ['properties' => [
            'sku' => ['type' => 'keyword'],
            'title' => ['type' => 'text'],
            'price' => ['type' => 'float'],
            'active' => ['type' => 'boolean'],
            'created_at' => ['type' => 'date'],
        ]]]]);
    }

    #[TestWith(['where', ['sku', null]])]
    #[TestWith(['where', ['', 'term', 1]])]
    #[TestWith(['where', ['price', [], 1]])]
    #[TestWith(['whereNull', [' ']])]
    #[TestWith(['whereNotNull', ['']])]
    #[TestWith(['minimumShouldMatch', [null]])]
    #[TestWith(['whereQueryString', ['x', []]])]
    #[TestWith(['whereMultiMatch', ['x', ['title', null]]])]
    #[TestWith(['orWhere', ['title', null]])]
    #[TestWith(['where', ['sku', '!=', null]])]
    #[TestWith(['where', ['title', '<>', null]])]
    #[TestWith(['where', ['price', '>=', null]])]
    #[TestWith(['where', ['price', '>', NAN]])]
    #[TestWith(['where', ['price', '<', ['value' => 1]]])]
    #[TestWith(['where', ['created_at', '<=', ' ']])]
    #[TestWith(['whereBetween', ['price', [null, null]]])]
    #[TestWith(['whereBetween', ['price', [0, null]]])]
    #[TestWith(['whereNotBetween', ['price', [null, 2]]])]
    #[TestWith(['whereNotBetween', ['price', [0, INF]]])]
    #[TestWith(['whereBetween', ['price', [['value' => 1], 2]]])]
    #[TestWith(['where', ['created_at', ['now-1d', null]]])]
    #[TestWith(['where', ['created_at', '=', ['', 'now']]])]
    #[TestWith(['where', ['sku', 'like', '  ']])]
    #[TestWith(['where', ['sku', 'not like', null]])]
    #[TestWith(['where', ['sku', 'not like', false]])]
    #[TestWith(['where', ['sku', 'like', ['value' => '%']]])]
    #[TestWith(['where', ['sku', 'prefix', ['value' => ' ']]])]
    #[TestWith(['where', ['sku', 'term', ['value' => null]]])]
    #[TestWith(['where', ['title', 'match', ['operator' => 'or']]])]
    #[TestWith(['where', ['title', 'match', ['query' => ' ', 'zero_terms_query' => 'all']]])]
    #[TestWith(['where', ['title', 'query_string', null]])]
    #[TestWith(['where', ['title', 'multi_match', ['query' => 'x', 'minimum_should_match' => null]]])]
    #[TestWith(['whereMatch', ['title', null]])]
    #[TestWith(['whereMatchWithMinimumShouldMatch', ['title', 'test', null]])]
    #[TestWith(['whereMatchPhraseWithSlop', ['title', null, ['slop' => 2]]])]
    #[TestWith(['whereQueryString', [null, ['title']]])]
    #[TestWith(['whereMultiMatch', [null, ['title']]])]
    #[TestWith(['whereDisMax', [[]]])]
    #[TestWith(['whereDisMax', [[null]]])]
    #[TestWith(['whereArray', [['price' => [0, 1], 'created_at' => ['now', null]], 'filter', 'between']])]
    public function test_invalid_input_never_changes_the_query_or_reaches_es(string $method, array $args): void
    {
        $client = new FakeEsClient();
        $query = $this->esQuery($client)->where('sku', 'item');
        $before = $query->toDslJson(optimized: false);
        $this->expectException(InvalidArgumentException::class);
        try {
            $query->{$method}(...$args);
        } finally {
            $this->assertSame($before, $query->toDslJson(optimized: false));
            $this->assertSame([], $client->calls);
        }
    }

    public function test_invalid_bound_in_a_nested_group_does_not_leave_a_partial_filter(): void
    {
        $query = $this->esQuery(new FakeEsClient())->where('active', false);
        $before = $query->toDslJson(optimized: false);
        $this->expectException(InvalidArgumentException::class);
        try {
            $query->whereNested('offers', static fn ($offers) => $offers->where('sku', 'abc')
                ->where(static fn ($group) => $group->orWhere('price', '<=', null)));
        } finally {
            $this->assertSame($before, $query->toDslJson(optimized: false));
        }
    }

    public function test_carbon_bounds_still_serialize_as_dates(): void
    {
        $date = Carbon::parse('2026-01-01', 'UTC');
        $query = $this->esQuery(new FakeEsClient())->whereBetween('created_at', [$date, 'now']);
        $must = json_decode($query->toDslJson(optimized: false), true)['query']['bool']['must'];
        $this->assertSame(['gte' => $date->toJSON(), 'lte' => 'now'], $must[0]['range']['created_at']);
    }

    public function test_backed_enums_keep_their_scalar_value_in_native_options_and_patterns(): void
    {
        $query = $this->esQuery(new FakeEsClient())
            ->where('sku', SkuValue::Zero)
            ->where('sku', 'prefix', ['value' => SkuValue::Zero])
            ->where('sku', 'like', SkuValue::Zero);
        $this->assertSame([
            ['term' => ['sku' => '0']],
            ['prefix' => ['sku' => ['value' => '0']]],
            ['wildcard' => ['sku' => '0']],
        ], json_decode($query->toDslJson(optimized: false), true)['query']['bool']['must']);
    }

    public function test_legitimate_values_and_native_options_keep_their_types_and_meaning(): void
    {
        $lookup = ['index' => 'lookup', 'id' => 0, 'path' => 'items'];
        $prefix = ['value' => '0', 'boost' => 2];
        $match = ['query' => 'a b', 'minimum_should_match' => '75%'];
        $query = $this->esQuery(new FakeEsClient())
            ->where('active', false)->where('sku', '')->where('price', '>=', 0)
            ->whereBetween('price', ['0', 2.5])->where('created_at', ['now-1d/d', 'now'])
            ->where('created_at', '<', '2026-01-01T00:00:00Z')->where('sku', 'like', 0)
            ->where('sku', 'prefix', $prefix)->where('title', $match)->whereIn('sku', $lookup)
            ->whereNull('deleted_at')->whereNotNull('created_at');
        $this->assertSame([
            ['term' => ['active' => false]],
            ['term' => ['sku' => '']],
            ['range' => ['price' => ['gte' => 0]]],
            ['range' => ['price' => ['gte' => '0', 'lte' => 2.5]]],
            ['range' => ['created_at' => ['gte' => 'now-1d/d', 'lte' => 'now']]],
            ['range' => ['created_at' => ['lt' => '2026-01-01T00:00:00Z']]],
            ['wildcard' => ['sku' => '0']],
            ['prefix' => ['sku' => $prefix]],
            ['match' => ['title' => $match]],
            ['terms' => ['sku' => $lookup]],
            ['bool' => ['must_not' => [['exists' => ['field' => 'deleted_at']]]]],
            ['exists' => ['field' => 'created_at']],
        ], json_decode($query->toDslJson(optimized: false), true)['query']['bool']['must']);
    }
}

enum SkuValue: string
{
    case Zero = '0';
}
