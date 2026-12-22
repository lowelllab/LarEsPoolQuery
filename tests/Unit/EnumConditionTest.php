<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\QueryDependencies;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class EnumConditionTest extends TestCase
{
    private function esQuery(FakeEsClient $client): QueryBuilder
    {
        return (new QueryBuilder($client, 'events', ['skip_bootstrap' => true]))
            ->loadFieldMapping(['events' => ['mappings' => ['properties' => [
                'until' => ['type' => 'date'], 'code' => ['type' => 'keyword'],
            ]]]]);
    }

    public function test_sdk_receives_the_validated_values_before_json_encoding(): void
    {
        $client = new FakeEsClient();
        $this->esQuery($client)
            ->where('until', '>', EnumText::Now)
            ->where('until', [EnumText::Yesterday, EnumText::Now])
            ->whereBetween('n', [EnumNumber::Zero, 9])
            ->where('code', ['value' => EnumText::Zero, 'boost' => 2])
            ->whereMatch('title', EnumText::Zero)
            ->whereQueryString(EnumText::Pattern, ['code'])
            ->get();
        $this->assertSame([
            ['range' => ['until' => ['gt' => 'now']]],
            ['range' => ['until' => ['gte' => 'now-1d/d', 'lte' => 'now']]],
            ['range' => ['n' => ['gte' => 0, 'lte' => 9]]],
            ['term' => ['code' => ['value' => '0', 'boost' => 2]]],
            ['match' => ['title' => ['query' => '0', 'operator' => 'or']]],
            ['query_string' => ['query' => 'a\\:b', 'fields' => ['code']]],
        ], $client->calls[0]['params']['body']['query']['bool']['must']);
    }

    public function test_static_enums_share_the_same_cache_as_their_typed_scalars(): void
    {
        $client = new FakeEsClient();
        foreach ([[EnumNumber::Zero, EnumText::Zero], [0, '0']] as [$int, $string]) {
            $query = $this->esQuery($client)->withCache()
                ->whereIn('code', [3 => $int, 5 => $string])
                ->whereNestedIn('offers', ['id' => $int], 'sku', [$string, '0', $int, 0]);
            $query->get();
            $query->paginate(5, 1);
        }
        $this->assertSame(['search', 'count', 'search'], array_column($client->calls, 'method'));
        $bool = $client->calls[0]['params']['body']['query']['bool'];
        $this->assertSame([0, '0'], $bool['must'][0]['terms']['code']);
        $this->assertSame([
            ['term' => ['offers.id' => 0]],
            ['terms' => ['offers.sku' => ['0', 0]]],
        ], $bool['filter'][0]['nested']['query']['bool']['filter']);
    }

    #[TestWith(['where', ['until', '>', EnumText::Now]])]
    #[TestWith(['whereBetween', ['until', [EnumText::Yesterday, EnumText::Now]]])]
    #[TestWith(['whereNotIn', ['until', [EnumText::Yesterday]]])]
    #[TestWith(['where', ['until', 'term', ['value' => EnumText::Now]]])]
    #[TestWith(['whereDisMax', [[['range' => ['until' => ['gt' => EnumText::Now]]]]]])]
    public function test_relative_dates_bypass_both_search_and_pagination_cache(string $method, array $args): void
    {
        $client = new FakeEsClient();
        $query = $this->esQuery($client)->withCache()->{$method}(...$args);
        for ($i = 0; $i < 2; ++$i) {
            $query->get();
            $query->paginate(5, 1);
        }
        $this->assertSame(['search', 'count', 'search', 'search', 'count', 'search'], array_column($client->calls, 'method'));
    }

    public function test_native_clauses_injected_by_extensions_cannot_hide_relative_dates(): void
    {
        foreach ([
            ['match' => ['until' => EnumText::Now]],
            ['term' => ['until' => ['value' => EnumText::Yesterday]]],
            ['terms' => ['until' => [EnumText::Now]]],
            ['query_string' => ['query' => EnumText::Now]],
        ] as $filter) {
            $request = ['index' => 'events', 'body' => ['post_filter' => $filter]];
            $this->assertSame('relative_time', QueryDependencies::analyze([$request])['bypass']);
        }
        $opaque = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \LogicException('Dependency analysis must not execute host serializers.');
            }
        };
        $query = ['range' => ['until' => ['gt' => $opaque]]];
        $request = ['index' => 'events', 'body' => ['query' => $query]];
        $this->assertSame('dynamic_query', QueryDependencies::analyze([$request])['bypass']);
    }

    public function test_invalid_enum_does_not_add_partial_conditions(): void
    {
        $client = new FakeEsClient();
        $query = $this->esQuery($client)->where('code', EnumText::Zero);
        $before = $query->toDslJson();
        $this->expectException(InvalidArgumentException::class);
        try {
            $query->whereNestedIn('offers', [], 'name', [EnumText::Zero, EnumText::Blank]);
        } finally {
            $this->assertSame($before, $query->toDslJson());
            $this->assertSame([], $client->calls);
        }
    }
}

enum EnumText: string
{
    case Now = 'now';
    case Yesterday = 'now-1d/d';
    case Zero = '0';
    case Pattern = 'a:b';
    case Blank = ' ';
}

enum EnumNumber: int
{
    case Zero = 0;
}
