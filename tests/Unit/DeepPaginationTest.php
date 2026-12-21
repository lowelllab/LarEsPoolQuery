<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class DeepPaginationTest extends TestCase
{
    private function query(FakeEsClient $client, array $options = []): QueryBuilder
    {
        return new QueryBuilder($client, 'items', $options + ['skip_bootstrap' => true]);
    }

    /** 按 id 排序的 16 条记录，模拟 ES 在游标和普通窗口下的行为。 */
    private function client(): FakeEsClient
    {
        return new class([], [], 16) extends FakeEsClient {
            public function search(array $params): array
            {
                parent::search($params);
                $offset = $params['body']['search_after'][0] ?? $params['from'] ?? 0;
                $ids = array_slice(range(1, 16), $offset, $params['size'] ?? 10);
                return ['hits' => [
                    'total' => ['value' => 16, 'relation' => 'eq'],
                    'hits' => array_map(fn ($id) => ['_id' => (string) $id, 'sort' => [$id]], $ids),
                ]];
            }
        };
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_skip_without_limit_respects_the_default_window_from_cache_and_es(bool $cached): void
    {
        $client = $this->client();
        $query = $this->query($client)->orderBy('id')->withCache($cached);
        if ($cached) {
            (clone $query)->take(16)->cacheFullResult()->get();
        }
        $query->skip(3)->take(0);
        $this->assertSame(array_map('strval', range(4, 13)), $query->get()->pluck('_id')->all());
        $this->assertCount(1, $client->calls);
        if (!$cached) {
            $this->assertSame(3, $client->calls[0]['params']['from']);
            $this->assertSame(10, $client->calls[0]['params']['size']);
        }
    }

    public function test_page_numbers_do_not_carry_a_cursor_or_change_the_builder(): void
    {
        $client = $this->client();
        $query = $this->query($client)->orderBy('id')->select('label')->take(5);
        request()->merge(['category' => 'chair', 'page' => '2']);
        $second = $query->paginate(2, null, ['title as name']);
        $this->assertSame([4], $second->last_sort);
        $this->assertSame(['3', '4'], array_column($second->items(), '_id'));
        foreach ([$second->previousPageUrl(), $second->nextPageUrl(), $second->url(7)] as $url) {
            $this->assertStringContainsString('category=chair', $url);
            $this->assertStringNotContainsString('last_sort', $url);
        }
        parse_str(parse_url($second->previousPageUrl(), PHP_URL_QUERY), $params);
        request()->replace($params);
        $this->assertSame(['1', '2'], array_column($query->paginate(2)->items(), '_id'));
        $this->assertSame(5, $query->getLimit());
        $this->assertSame(['label'], $client->calls[3]['params']['_source']);
    }

    #[TestWith([2])]
    #[TestWith([10000])]
    public function test_cursor_navigation_depends_on_the_lookahead_row_not_the_display_page(int $window): void
    {
        $client = $this->client();
        $query = $this->query($client, ['max_result_window' => $window])->withCache()->orderBy('id');
        request()->merge(['page' => '10001', 'last_sort' => '[12]', 'tag' => 'x']);
        $page = $query->paginate(2);
        $page->appends(['last_sort' => '[1]', 'scroll_token' => 'old']);
        $this->assertSame(['13', '14'], array_column($page->items(), '_id'));
        $this->assertNull($page->previousPageUrl());
        $this->assertNull($page->url(5));
        $this->assertCount(1, $page->toArray()['links']);
        $this->assertSame([14], $page->last_sort);
        parse_str(parse_url($page->nextPageUrl(), PHP_URL_QUERY), $next);
        $this->assertSame(['tag' => 'x', 'last_sort' => '[14]', 'page' => '10002'], $next);

        $calls = count($client->calls);
        $this->assertSame($page->items(), $query->paginate(2)->items());
        $this->assertCount($calls, $client->calls);
        $this->assertArrayNotHasKey('from', $client->calls[1]['params']);
        request()->replace($next);
        $last = $query->paginate(2);
        $this->assertSame(['15', '16'], array_column($last->items(), '_id'));
        $this->assertNull($last->nextPageUrl());
        $this->assertSame([], $last->toArray()['links']);
        request()->replace([]);
        $this->assertSame(['1', '2'], array_column($query->paginate(2)->items(), '_id'));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['0'])]
    #[TestWith(['[]'])]
    #[TestWith(['{"0":1}'])]
    #[TestWith(['[[1]]'])]
    #[TestWith(['[1,2]'])]
    #[TestWith([['id' => 2]])]
    public function test_bad_request_cursors_never_restart_the_first_page(mixed $value): void
    {
        $client = $this->client();
        $query = $this->query($client, ['throw_exceptions' => false])->orderBy('id')->take(5);
        request()->merge(['last_sort' => $value]);
        try {
            $query->autoPaginate(2);
            $this->fail('Invalid cursor accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $client->calls);
            $this->assertSame(5, $query->getLimit());
        }
    }

    public function test_cursor_preserves_null_zero_and_false_sort_values(): void
    {
        $query = $this->query($client = new FakeEsClient())->orderBy('rank')->orderBy('active')->orderBy('id');
        request()->merge(['last_sort' => '[null,false,0]']);
        $query->paginate(2);
        $this->assertSame([null, false, 0], $client->calls[1]['params']['body']['search_after']);
    }

    public function test_cursor_paginate_starts_on_page_one_and_tracks_forward_without_offset(): void
    {
        $client = $this->client();
        $query = $this->query($client, ['max_result_window' => 5])->orderBy('id')->withCache();
        $page = $query->cursorPaginate(4);
        $this->assertSame(16, $page->total());
        $this->assertNull($page->previousPageUrl());
        $this->assertNull($page->url(4));
        $this->assertSame([4], $page->last_sort);
        $this->assertSame(5, $client->calls[1]['params']['size']);
        $this->assertArrayNotHasKey('from', $client->calls[1]['params']);
        $this->assertArrayNotHasKey('search_after', $client->calls[1]['params']['body']);
        $this->assertSame($page->nextPageUrl(), $query->cursorPaginate(4)->nextPageUrl());
        $this->assertCount(2, $client->calls);
        $ids = array_column($page->items(), '_id');
        while ($url = $page->nextPageUrl()) {
            parse_str(parse_url($url, PHP_URL_QUERY), $params);
            request()->replace($params);
            $page = $query->cursorPaginate(4);
            $this->assertLessThanOrEqual(4, $page->currentPage());
            array_push($ids, ...array_column($page->items(), '_id'));
        }
        $this->assertSame(array_map('strval', range(1, 16)), $ids);
    }

    public function test_incomplete_cursor_page_cannot_produce_an_empty_page_or_pollute_the_builder(): void
    {
        $client = new FakeEsClient([], ['timed_out' => true, 'hits' => ['hits' => []]]);
        $query = $this->query($client, ['throw_exceptions' => false])->orderBy('id')->withCache()->take(3);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $query->cursorPaginate(1);
                $this->fail('Incomplete page accepted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('incomplete', $error->getMessage());
                $this->assertSame(3, $query->getLimit());
            }
        }
        $this->assertSame(['count', 'search', 'count', 'search'], array_column($client->calls, 'method'));
    }

    public function test_invalid_windows_fail_before_sending_requests(): void
    {
        $client = $this->client();
        $query = $this->query($client, ['throw_exceptions' => false])->orderBy('id');
        foreach ([
            fn ($q) => $q->take(-1)->get(),
            fn ($q) => $q->skip(-1)->get(),
            fn ($q) => $q->skip(9991)->get(),
            fn ($q) => $q->take(10001)->get(),
            fn ($q) => $q->paginate(0),
            fn ($q) => $q->paginate(1, [1]),
            fn ($q) => $q->cursorPaginate(1, 2),
            fn ($q) => $q->skip(1)->cursorPaginate(1),
            fn ($q) => $this->query($client)->cursorPaginate(1),
            fn ($q) => $this->query($client, ['max_result_window' => 1])->orderBy('id')->cursorPaginate(1),
            fn ($q) => $q->skip(1)->searchAfter([1])->paginate(2),
            fn ($q) => $q->searchAfter([])->get(),
            fn ($q) => $q->searchAfter([NAN])->get(),
            fn ($q) => (new SearchAfterIterator($q))->setPageSize(0),
        ] as $invalid) {
            try {
                $invalid(clone $query);
                $this->fail('Invalid window or cursor accepted.');
            } catch (InvalidArgumentException) {
                $this->assertSame([], $client->calls);
            }
        }
    }

    public function test_auto_pagination_does_not_count_twice_on_an_uncached_request(): void
    {
        $query = $this->query($client = $this->client())->orderBy('id');
        $this->assertSame(16, $query->autoPaginate(4)->total());
        $this->assertSame(['count', 'search'], array_column($client->calls, 'method'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_non_unique_boundary_values_must_not_silently_skip_records(bool $iterator): void
    {
        $client = new FakeEsClient([], ['hits' => ['hits' => [
            ['_id' => '1', 'sort' => [1]], ['_id' => '2', 'sort' => [2]], ['_id' => '3', 'sort' => [2]],
        ]]], 16);
        $query = $this->query($client, ['throw_exceptions' => false])->orderBy('region')->take(2);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unique sortable field');
        if ($iterator) {
            (new SearchAfterIterator($query))->rewind();
        } else {
            $query->cursorPaginate(2);
        }
    }

    #[TestWith([2])]
    #[TestWith([5])]
    public function test_iterator_rewinds_and_does_not_probe_past_the_final_page(int $window): void
    {
        $client = $this->client();
        $query = $this->query($client, ['max_result_window' => $window])->orderBy('id')->take(2)->withCache();
        $iterator = new SearchAfterIterator($query->searchAfter([8]));
        for ($round = 0; $round < 2; ++$round) {
            $client->calls = [];
            $ids = [];
            foreach ($iterator as $page) {
                $this->assertCount(2, $page);
                array_push($ids, ...$page->pluck('_id')->all());
            }
            $this->assertSame(array_map('strval', range(1, 16)), $ids);
            $this->assertCount($window === 2 ? 16 : 8, $client->calls);
        }
        $this->assertSame(['9', '10'], $query->get()->pluck('_id')->all());
    }

    #[TestWith([null])]
    #[TestWith([[1, 2]])]
    #[TestWith([[1]])]
    public function test_iterator_rejects_missing_wrong_width_or_stalled_cursors(?array $sort): void
    {
        $client = new FakeEsClient([], ['hits' => ['hits' => [
            ['_id' => '1', 'sort' => $sort], ['_id' => '2', 'sort' => [2]],
        ]]]);
        $iterator = new SearchAfterIterator($this->query($client)->orderBy('id')->take(1));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sort values');
        $iterator->rewind();
        $iterator->next();
    }

    public function test_pit_respects_the_window_per_request_but_take_can_span_multiple_requests(): void
    {
        $client = $this->createMockForIntersectionOfInterfaces([EsClientInterface::class, PointInTimeClientInterface::class]);
        $client->method('openPointInTime')->willReturn(['id' => 'pit']);
        $client->expects($this->exactly(2))->method('search')->willReturnCallback(function (array $request): array {
            $this->assertSame(2, $request['body']['size']);
            $ids = isset($request['body']['search_after']) ? [3, 4] : [1, 2];
            return ['hits' => ['hits' => array_map(fn ($id) => ['_id' => (string) $id, 'sort' => [$id]], $ids)]];
        });
        $client->expects($this->once())->method('closePointInTime')->willReturn(['succeeded' => true]);
        $query = new QueryBuilder($client, 'items', [
            'skip_bootstrap' => true, 'max_result_window' => 2,
            'capabilities' => $this->createMock(CapabilitiesInterface::class),
        ]);
        $this->assertSame(['1', '2', '3'], array_column(iterator_to_array($query->take(3)->pitIterator()), '_id'));
    }
}
