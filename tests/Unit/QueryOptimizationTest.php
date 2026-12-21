<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class QueryOptimizationTest extends TestCase
{
    private function builder(FakeEsClient $client, array $options = []): QueryBuilder
    {
        return new QueryBuilder($client, 'test_index', [
            'skip_bootstrap' => true,
            'throw_exceptions' => false,
            'optimization' => $options,
        ]);
    }

    public function test_preview_is_read_only_and_matches_the_actual_request_including_subclass_filters(): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'test_index', ['skip_bootstrap' => true]) extends EsQueryBuilderIntegrated {
            public int $calls = 0;

            protected function buildParams(bool $count = false): array
            {
                ++$this->calls;
                $params = parent::buildParams($count);
                $params['body']['query']['bool']['filter'][] = ['term' => ['group' => 'A']];
                return $params;
            }
        };
        $query->where('group', 'term', 'A', 'filter')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'term', 1)))
            ->orderBy('id');
        $raw = $query->toDslJson(optimized: false);
        $json = $query->toDslJson();
        $stats = $query->queryStats();
        $this->assertSame(3, $stats['before']['bool_count']);
        $this->assertSame(1, $stats['bool_count']);
        $this->assertSame(2, $stats['leaf_count']);
        $this->assertSame(strlen($raw), $stats['dsl_bytes']);
        $this->assertSame(strlen($json), $stats['optimized_bytes']);
        $this->assertLessThan(strlen($raw), strlen($json));
        $this->assertSame(json_decode($json, true), json_decode($query->toSql(), true));
        $this->assertSame($stats, $query->queryStats());
        $this->assertSame(0, $query->calls);
        $this->assertSame([], $client->calls);

        $query->get();
        $this->assertSame(1, $query->calls);
        $this->assertSame(json_decode($json, true), $client->calls[0]['params']['body']);
        $this->assertSame($raw, $query->optimizeDsl(false)->toDslJson());
        $this->assertSame($json, $query->optimizeDsl()->toDslJson());
    }

    public function test_effective_query_is_used_for_caching_and_limits_even_after_a_cache_hit(): void
    {
        $client = new FakeEsClient();
        $plain = $this->builder($client)->where('status', 'term', 1, 'filter')->withCache();
        $plain->get();
        (clone $plain)->where('status', 'term', 1, 'filter')->get();
        $this->assertCount(1, $client->calls);

        $options = ['complexity' => ['mode' => 'throw', 'max_clauses' => 0]];
        $query = $this->builder($client, $options)->where('status', 'term', 1, 'filter')->withCache();
        $this->assertCount(1, $query->queryStats()['warnings']);
        $this->expectException(InvalidArgumentException::class);
        $query->get();
    }

    #[TestWith(['get'])]
    #[TestWith(['count'])]
    #[TestWith(['find'])]
    #[TestWith(['paginate'])]
    #[TestWith(['simplePaginate'])]
    #[TestWith(['scrollPaginate'])]
    #[TestWith(['pitIterator'])]
    #[TestWith(['aggregate'])]
    public function test_over_budget_requests_are_rejected_before_io_even_in_fallback_mode(string $method): void
    {
        $client = new FakeEsClient();
        $query = $this->builder($client, [
            'enabled' => 'false',
            'complexity' => ['mode' => 'throw', 'max_nested' => '0'],
        ])->whereNestedIn('items', ['tag' => 'secret'], 'sku', ['private']);
        $this->assertCount(1, $query->queryStats()['warnings']);
        try {
            match ($method) {
                'find' => $query->find('1'),
                'aggregate' => $query->aggregate('sum', 'qty', 'total'),
                'pitIterator' => iterator_to_array($query->pitIterator()),
                default => $query->$method(),
            };
            $this->fail("Missing complexity check in {$method}");
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('max_nested', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
        $this->assertSame([], $client->calls);
    }

    public function test_find_checks_the_final_id_filter(): void
    {
        $client = new FakeEsClient();
        $query = $this->builder($client, ['complexity' => ['mode' => 'throw', 'max_clauses' => 1]])
            ->where('status', 1);
        $this->assertSame([], $query->queryStats()['warnings']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_clauses');
        try {
            $query->find('1');
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_terms_limits_apply_after_merging_and_before_cache_and_io(): void
    {
        $client = new FakeEsClient();
        $build = fn (array $limits) => $this->builder($client, [
            'merge_exact_terms' => true, 'complexity' => ['mode' => 'throw'] + $limits,
        ])->whereNested('items', static fn ($nested) => $nested
            ->orWhere('sku', 'term', 'secret')->orWhere('sku', 'term', 'other'), 'filter')
            ->whereIn('status', [1, 2])->withCache();
        $query = $build(['max_terms_values' => 2, 'max_total_terms_values' => 4]);
        $stats = $query->queryStats();
        $this->assertSame(2, $stats['before']['terms_values']);
        $this->assertSame(4, $stats['terms_values']);
        $query->get();
        foreach (['max_terms_values' => 1, 'max_total_terms_values' => 3] as $name => $limit) {
            $limited = $build([$name => $limit]);
            $this->assertCount(1, $limited->queryStats()['warnings']);
            try {
                $limited->get();
                $this->fail('Expected explicit terms limit.');
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString($name, $error->getMessage());
                $this->assertStringNotContainsString('secret', $error->getMessage());
            }
        }
        $this->assertSame(['search'], array_column($client->calls, 'method'));
    }

    public function test_limits_use_optimized_body_bytes_and_partial_settings_inherit_other_limits(): void
    {
        config(['elasticsearch.query_builder.optimization.complexity' => ['mode' => 'throw', 'max_clauses' => 1]]);
        $client = new FakeEsClient();
        $limit = strlen($this->builder($client)->where('status', 'term', 1, 'filter')->toDslJson());
        $query = $this->builder($client, ['complexity' => ['max_dsl_bytes' => $limit]])
            ->where('status', 'term', 1, 'filter')
            ->where('status', 'term', 1, 'filter')
            ->orderBy('status');
        $this->assertCount(1, $query->queryStats()['warnings']);
        $this->assertSame(0, $query->count());
        $this->assertSame(['count'], array_column($client->calls, 'method'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_dsl_bytes');
        $query->get();
    }

    public function test_warn_mode_does_not_log_query_values_or_prevent_execution(): void
    {
        $client = new FakeEsClient();
        $query = $this->builder($client, ['complexity' => ['max_depth' => 1]])
            ->where('status', 'term', 'secret');
        Log::shouldReceive('warning')->once()->with('ES query complexity limit exceeded', [
            'warnings' => ['max_depth exceeded (2 > 1)'],
        ]);
        $query->queryStats();
        $query->get();
        $this->assertCount(1, $client->calls);
    }

    public function test_logging_failure_cannot_block_a_valid_query_and_disabled_optimization_keeps_empty_slots(): void
    {
        $client = new FakeEsClient();
        $query = new QueryBuilder($client, 'test_index', [
            'skip_bootstrap' => true,
            'log_queries' => true,
            'optimization' => [
                'enabled' => 'false',
                'complexity' => ['max_depth' => 1],
            ],
        ]);
        $query->where('status', 'term', 1);
        Log::shouldReceive('warning')->twice()->andThrow(new \RuntimeException('unavailable'));
        Log::shouldReceive('debug')->times(4)->andThrow(new \RuntimeException('unavailable'));
        $this->assertSame($query->toDslJson(optimized: false), $query->toDslJson());
        $query->withCache()->get();
        $query->get();
        $this->assertCount(1, $client->calls);
        $this->assertSame([], $client->calls[0]['params']['body']['query']['bool']['filter']);
    }
}
