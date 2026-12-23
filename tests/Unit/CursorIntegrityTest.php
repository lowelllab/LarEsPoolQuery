<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class CursorIntegrityTest extends TestCase
{
    private function client(): FakeEsClient
    {
        return new class([], [], 6) extends FakeEsClient {
            public function search(array $params): array
            {
                parent::search($params);
                $offset = $params['body']['search_after'][0] ?? $params['from'] ?? 0;
                $ids = array_slice(range(1, 6), $offset, $params['size']);
                $hits = ['hits' => array_map(static fn ($id) => [
                    '_id' => (string) $id, 'sort' => [$id], '_source' => ['sort' => 'business'],
                ], $ids)];
                if (($params['body']['track_total_hits'] ?? null) !== false) {
                    $hits['total'] = ['value' => 6, 'relation' => 'eq'];
                }
                return ['hits' => $hits];
            }
        };
    }

    private function esQuery(EsClientInterface $client, array $options = []): QueryBuilder
    {
        return new class($client, 'items', $options + [
            'skip_bootstrap' => true, 'throw_exceptions' => false,
        ]) extends QueryBuilder {
            public array $allowed = [];
            public string $mode = 'filter';

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['query']['bool']['filter'][] = ['term' => ['tenant' => 'A']];
                return $params;
            }

            protected function processResults(array $response): Collection
            {
                $rows = parent::processResults($response);
                return match ($this->mode) {
                    'reverse' => $rows->reverse(),
                    'duplicate' => $rows->concat($rows),
                    'change' => $rows->map(static fn ($row) => ['_sort' => [999]] + $row),
                    default => $rows->filter(fn ($row) => in_array($row['_id'], $this->allowed, true)),
                };
            }

            protected function resultCacheScope(): string
            {
                return $this->mode . '-' . implode('-', $this->allowed);
            }
        };
    }

    #[TestWith([1, 2])]
    #[TestWith([2, 2])]
    #[TestWith([2, 3])]
    #[TestWith([3, 3])]
    #[TestWith([3, 10])]
    public function test_each_visibility_pattern_returns_the_same_rows_in_order(int $size, int $window): void
    {
        $query = $this->esQuery($this->client(), ['max_result_window' => $window])->orderBy('id')->take($size);
        // 穷举 6 条文档的 64 种保留组合，包含整批为空、过滤尾部和恰好整页。
        for ($mask = 0; $mask < 64; ++$mask) {
            $expected = [];
            foreach (range(1, 6) as $i) {
                if ($mask & (1 << ($i - 1))) {
                    $expected[] = (string) $i;
                }
            }
            $query->allowed = $expected;
            $actual = [];
            foreach (new SearchAfterIterator($query) as $batch) {
                $actual[] = $batch->pluck('_id')->all();
                if (count($actual) > 6) {
                    $this->fail('Cursor did not stop.');
                }
            }
            $this->assertSame(array_chunk($expected, $size), $actual, "Visibility mask {$mask}");
        }
    }

    #[TestWith([1, ['1', '5', '6'], ['5', '6']])]
    #[TestWith([1, ['1'], []])]
    #[TestWith([6, ['1', '6'], []])]
    public function test_resuming_skips_completed_rows_even_after_empty_batches(int $after, array $allowed, array $expected): void
    {
        $client = $this->client();
        $query = $this->esQuery($client, ['max_result_window' => 2])->orderBy('id')->take(2)->searchAfter([$after]);
        $query->allowed = $allowed;
        $iterator = new SearchAfterIterator($query);
        for ($i = 0; $i < 2; ++$i) {
            $client->calls = [];
            $rows = [];
            foreach ($iterator as $page) {
                array_push($rows, ...$page->pluck('_id')->all());
            }
            $this->assertSame($expected, $rows);
            $this->assertSame([$after], $client->calls[0]['params']['body']['search_after'] ?? null);
            $this->assertSame(['search'], array_unique(array_column($client->calls, 'method')));
        }
    }

    public function test_cached_cursor_keeps_visible_sort_and_continues_past_filtered_batches(): void
    {
        $client = $this->client();
        $query = $this->esQuery($client, ['max_result_window' => 2])->orderBy('id')->withCache();
        $query->allowed = ['1', '2', '6'];
        $page = $query->cursorPaginate(2);
        $this->assertSame(['1', '2'], array_column($page->items(), '_id'));
        $this->assertSame([2], $page->last_sort);
        $this->assertSame('business', $page->items()[1]['sort']);
        $this->assertSame(6, $page->total());
        $this->assertNotNull($page->nextPageUrl());
        $calls = $client->calls;
        $this->assertSame(['search'], array_unique(array_column($calls, 'method')));
        foreach ($calls as $batch => $call) {
            $this->assertSame($batch === 0, $call['params']['body']['track_total_hits']);
            $this->assertSame(['term' => ['tenant' => 'A']], $call['params']['body']['query']['bool']['filter'][0]);
        }
        $page->getCollection()->pop();
        $cached = $query->cursorPaginate(2);
        $this->assertSame([2], $cached->last_sort);
        $this->assertSame(['1', '2'], array_column($cached->items(), '_id'));
        $this->assertSame($calls, $client->calls);
        $next = $query->searchAfter($cached->last_sort)->cursorPaginate(2, 2);
        $this->assertSame(['6'], array_column($next->items(), '_id'));
        $this->assertSame(6, $next->total());
        $this->assertNull($next->nextPageUrl());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_exhausting_the_scan_budget_never_returns_or_caches_partial_pages(bool $iterator): void
    {
        $client = $this->client();
        $query = $this->esQuery($client, ['cursor_max_requests' => '2', 'max_result_window' => 2])
            ->orderBy('id')->withCache()->take(2);
        $query->allowed = ['1', '6'];
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            try {
                $iterator ? (new SearchAfterIterator($query))->rewind() : $query->cursorPaginate(2);
                $this->fail('The remaining hits must not be silently lost.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('cursor_max_requests', $error->getMessage());
            }
            $this->assertSame(2 * $attempt, count(array_keys(array_column($client->calls, 'method'), 'search', true)));
        }
    }

    #[TestWith([0])]
    #[TestWith(['-1'])]
    #[TestWith([true])]
    public function test_invalid_scan_budgets_are_rejected(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->esQuery($this->client(), ['cursor_max_requests' => $value]);
    }

    #[TestWith(['reverse'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['change'])]
    public function test_a_processor_cannot_reorder_duplicate_or_rewrite_cursors(string $mode): void
    {
        $query = $this->esQuery($this->client())->orderBy('id');
        $query->mode = $mode;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('preserve hit order');
        $query->cursorPaginate(2);
    }

    public function test_ambiguous_raw_boundaries_are_not_hidden_by_filtering(): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 3, 'hits' => [
            ['_id' => '1', 'sort' => [1]], ['_id' => '2', 'sort' => [2]], ['_id' => '3', 'sort' => [2]],
        ]]]);
        $query = $this->esQuery($client)->orderBy('rank');
        $query->allowed = ['1', '2'];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unique sortable field');
        $query->cursorPaginate(2);
    }

    public function test_incompatible_group_cursors_are_rejected_before_the_first_request(): void
    {
        $client = $this->client();
        $query = $this->esQuery($client)->distinct('group');
        foreach ([
            fn () => (clone $query)->orderBy('id')->cursorPaginate(1),
            fn () => (new SearchAfterIterator((clone $query)->orderBy('group')->orderBy('id')))->rewind(),
            fn () => (clone $query)->orderBy('id')->searchAfter([1])->take(1)->get(),
        ] as $read) {
            try {
                $read();
                $this->fail('This sort cannot page through collapsed results.');
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString('collapse field', $error->getMessage());
            }
        }
        $this->assertSame([], $client->calls);
    }

    public function test_lossy_float_is_rejected_while_an_exact_json_integer_round_trips(): void
    {
        $this->assertSame(['18446744073709551615'], SearchAfterPaginator::cursor('[18446744073709551615]'));
        $client = new FakeEsClient([], ['hits' => ['total' => 1, 'hits' => [
            ['_id' => '1', 'sort' => [(float) '18446744073709551615']],
        ]]]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('decimal strings');
        $this->esQuery($client)->orderBy('rank')->cursorPaginate(2);
    }

    #[TestWith(['duplicate', 1, UnexpectedValueException::class])]
    #[TestWith(['filter', 1.8446744073709552E19, InvalidArgumentException::class])]
    public function test_pit_closes_the_latest_snapshot_even_if_rows_or_sort_values_are_invalid(
        string $mode, int|float $sort, string $exception,
    ): void {
        $client = $this->createMockForIntersectionOfInterfaces([EsClientInterface::class, PointInTimeClientInterface::class]);
        $client->method('openPointInTime')->willReturn(['id' => 'first']);
        $client->expects($this->once())->method('search')->willReturn([
            'pit_id' => 'latest', 'hits' => ['hits' => [['_id' => '1', 'sort' => [$sort]]]],
        ]);
        $client->expects($this->once())->method('closePointInTime')
            ->with(['body' => ['id' => 'latest']])->willReturn(['succeeded' => true]);
        $query = $this->esQuery($client, ['capabilities' => $this->createStub(CapabilitiesInterface::class)]);
        $query->mode = $mode;
        $this->expectException($exception);
        iterator_to_array($query->pitIterator(2));
    }
}
