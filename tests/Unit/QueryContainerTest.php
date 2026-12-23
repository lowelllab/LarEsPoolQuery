<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Lowell\EsQueryBuilder\Advanced\ExportGuard;
use Lowell\EsQueryBuilder\Cache\QueryDependencies;
use Lowell\EsQueryBuilder\Query\Optimization\DslOptimizer;
use Lowell\EsQueryBuilder\Query\Optimization\QueryComplexityAnalyzer;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Query\QueryValidator;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;

final class QueryContainerTest extends TestCase
{
    private static function dependencies(array $body): array
    {
        return QueryDependencies::analyze([['index' => 'items', 'body' => $body]]);
    }

    public function test_dis_max_preserves_lookup_dependencies_and_sends_the_same_structure_it_checked(): void
    {
        $client = new FakeEsClient();
        $lookup = ['index' => 'lists', 'id' => '42', 'path' => 'allowed'];
        $filter = [['terms' => ['sku' => $lookup]]];
        $query = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true]))
            ->whereDisMax([['bool' => collect(['filter' => $filter])]]);
        $query->get();
        $body = $client->calls[0]['params']['body'];
        $this->assertSame([['bool' => ['filter' => $filter]]], $body['query']['bool']['must'][0]['dis_max']['queries']);
        $this->assertSame(['indices' => ['lists'], 'bypass' => null], self::dependencies($body));
        $this->assertSame(1, $query->queryStats()['leaf_count']);
        $this->assertSame(0, $query->queryStats()['terms_values']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('terms lookup');
        ExportGuard::fixedBody('items', $body);
    }

    public function test_direct_analysis_sees_function_filters_and_post_filters_and_ignores_payloads(): void
    {
        $lookup = static fn ($index) => (object) ['terms' => collect(['sku' => collect([
            'index' => $index, 'id' => '42', 'path' => 'allowed',
        ])])];
        $body = [
            'query' => collect(['function_score' => collect([
                'query' => $lookup('allowed'),
                'functions' => collect([collect([
                    'filter' => collect(['bool' => collect(['must_not' => collect([$lookup('denied')])])]),
                    'weight' => 2,
                ])]),
            ])]),
            'post_filter' => ['terms' => collect(['filter' => collect([1, 2, 3])])],
            'script_fields' => collect(['v' => collect(['script' => collect([
                'source' => 'params.x', 'params' => ['x' => $lookup('unrelated')],
            ])])]),
        ];
        $this->assertSame(['indices' => ['denied', 'allowed'], 'bypass' => null], self::dependencies($body));
        $stats = QueryComplexityAnalyzer::analyze($body, $body);
        $this->assertSame(3, $stats['leaf_count']);
        $this->assertSame(3, $stats['terms_values']);
        $this->assertSame(strlen(json_encode($body, JSON_THROW_ON_ERROR)), $stats['dsl_bytes']);
        $this->assertSame('dynamic_query', self::dependencies($body + [
            'sort' => collect([collect(['score' => collect(['nested' => ['path' => 'a']])])]),
        ])['bypass']);
    }

    public function test_shallow_container_reads_handle_dates_at_each_supported_level(): void
    {
        foreach ([
            ['range' => collect(['expires' => collect(['gte' => 'now'])])],
            ['terms' => collect(['day' => collect(['now-1d'])])],
            ['term' => collect(['day' => collect(['value' => 'now/d'])])],
            ['match' => (object) ['day' => collect(['query' => 'now'])]],
            ['query_string' => collect(['query' => 'expires:>=now'])],
        ] as $condition) {
            $this->assertSame('relative_time', self::dependencies(['post_filter' => $condition])['bypass']);
        }
    }

    public function test_ambiguous_should_in_a_collection_function_is_rejected_before_cache_or_search(): void
    {
        $client = new FakeEsClient();
        $ambiguous = collect(['bool' => collect([
            'filter' => ['term' => ['sku' => 1]],
            'should' => collect([['term' => ['sku' => 2]]]),
        ])]);
        $query = new QueryBuilder($client, 'items', ['skip_bootstrap' => true]);
        $query->withCache()->whereDisMax(collect([collect(['function_score' => collect([
            'functions' => collect([collect(['filter' => $ambiguous, 'weight' => 1])]),
        ])])]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum_should_match');
        try {
            $query->get();
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_collection_candidates_cannot_bypass_limits_with_optimization_disabled(): void
    {
        $client = new FakeEsClient();
        $query = new QueryBuilder($client, 'items', [
            'skip_bootstrap' => true,
            'optimization' => ['complexity' => ['mode' => 'throw', 'max_terms_values' => 2]],
        ]);
        $query->optimizeDsl(false)->whereDisMax([['bool' => collect([
            'filter' => collect([['terms' => collect(['n' => collect([1, 2, 3])])]]),
            'should' => collect(),
        ])]]);
        $this->assertSame(3, $query->queryStats()['max_terms_values']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_terms_values exceeded (3 > 2)');
        try {
            $query->get();
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_optimizer_preserves_json_objects_and_does_not_rewrite_the_original_collection(): void
    {
        $term = collect(['term' => (object) ['sku' => 0]]);
        $filters = collect([$term, $term, ['match_all' => new stdClass()], ['term' => (object) [0 => 'x']]]);
        $body = ['post_filter' => (object) ['bool' => collect(['filter' => $filters])]];
        $optimized = DslOptimizer::optimize($body);
        $this->assertSame(4, $filters->count());
        $this->assertSame(
            '{"post_filter":{"bool":{"filter":[{"term":{"sku":0}},{"match_all":{}},{"term":{"0":"x"}}]}}}',
            json_encode($optimized, JSON_THROW_ON_ERROR),
        );
    }

    public function test_opaque_objects_never_execute_during_inspection_and_cannot_hide_query_structure(): void
    {
        $opaque = new class extends stdClass implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new LogicException('Unexpected serializer.');
            }
        };
        $derived = new class extends Collection {
            public function all(): array
            {
                throw new LogicException('Unexpected all().');
            }
        };
        foreach ([
            ['bool' => $opaque], ['terms' => $opaque], ['terms' => ['sku' => $opaque]],
            ['range' => ['day' => $derived]], ['function_score' => ['functions' => [$opaque]]],
        ] as $condition) {
            $this->assertSame('dynamic_query', self::dependencies(['query' => $condition])['bypass']);
        }
        $this->expectException(InvalidArgumentException::class);
        QueryValidator::assertQueryBooleans(['bool' => $opaque], 'query');
    }

    public function test_arrayable_members_are_not_silently_reinterpreted_or_executed(): void
    {
        $item = new class implements Arrayable {
            public function toArray(): array
            {
                throw new LogicException('Unexpected toArray().');
            }
        };
        $this->expectException(InvalidArgumentException::class);
        QueryValidator::assertQueryBooleans(['bool' => collect(['must' => $item])], 'query');
    }

    #[TestWith(['builder'])]
    #[TestWith(['optimizer'])]
    #[TestWith(['stats'])]
    public function test_recursive_containers_are_rejected_before_serialization(string $entry): void
    {
        $cycle = collect();
        $cycle->put('bool', collect(['filter' => $cycle]));
        $body = ['query' => $cycle];
        $this->assertSame('dynamic_query', self::dependencies($body)['bypass']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nesting');
        match ($entry) {
            'builder' => (new QueryBuilder(new FakeEsClient(), 'items', ['skip_bootstrap' => true]))
                ->whereDisMax([$cycle])->toDslJson(),
            'optimizer' => DslOptimizer::optimize($body),
            'stats' => QueryComplexityAnalyzer::analyze($body, $body),
        };
    }
}
