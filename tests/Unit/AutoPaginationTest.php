<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Pagination\PaginationContext;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class AutoPaginationTest extends TestCase
{
    private function autoPageBuilder(FakeEsClient $client, array $options = []): QueryBuilder
    {
        return (new QueryBuilder($client, 'catalog', $options + ['skip_bootstrap' => true]))->orderBy('rank');
    }

    #[TestWith([199999])]
    #[TestWith([200000])]
    #[TestWith([200001])]
    public function test_only_the_first_page_chooses_by_total(int $total): void
    {
        $client = new FakeEsClient([], [
            '_scroll_id' => 'snapshot',
            'hits' => ['total' => $total, 'hits' => [['_id' => '1'], ['_id' => '2']]],
        ], $total);
        request()->replace(['page' => '1', 'pageSize' => '2']);
        $query = $this->autoPageBuilder($client);
        $page = $query->autoPaginate();
        $this->assertSame($total, $page->total());
        $this->assertSame($total > 200000 ? ['search', 'search'] : ['search'], array_column($client->calls, 'method'));
        $this->assertTrue($client->calls[0]['params']['body']['track_total_hits']);
        $this->assertSame($total > 200000, isset($client->calls[1]['params']['scroll']));
        $this->assertSame($total > 200000, $page->scroll_token !== null);
        $this->assertSame($total > 200000, str_contains($page->nextPageUrl(), 'scroll_token'));
        if ($page->scroll_token !== null) {
            $this->assertTrue($query->clearScroll($page->scroll_token));
        }
    }

    #[TestWith([199999])]
    #[TestWith([200000])]
    #[TestWith([200001])]
    public function test_plain_next_page_never_needs_a_session_or_a_second_mode_selection(int $total): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => $total, 'hits' => [['_id' => '3'], ['_id' => '4']]]], $total);
        $query = $this->autoPageBuilder($client, [
            'pagination_context' => new PaginationContext('/items', ['page' => '2', 'pageSize' => '2']),
            'max_result_window' => 6,
        ])->withCache();
        for ($i = 0; $i < 2; ++$i) {
            $page = $query->autoPaginate();
            $this->assertSame(['3', '4'], array_column($page->items(), '_id'));
            $this->assertSame($total, $page->total());
            $this->assertSame(3, $page->lastPage());
            $this->assertNull($page->scroll_token);
            $this->assertStringContainsString('page=3', $page->nextPageUrl());
        }
        // 缓存命中时连总数也无需读取，不因数据量跨过阈值另作判断。
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertSame(2, $client->calls[0]['params']['from']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_plain_link_cannot_switch_to_scroll_to_bypass_the_window(bool $throw): void
    {
        request()->replace(['page' => '3']);
        $client = new FakeEsClient(countValue: 200001);
        $query = $this->autoPageBuilder($client, ['max_result_window' => 4, 'throw_exceptions' => $throw]);
        if ($throw) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('max_result_window');
            try {
                $query->autoPaginate(2);
            } finally {
                $this->assertSame([], $client->calls);
            }
        } else {
            $page = $query->autoPaginate(2);
            $this->assertSame(200001, $page->total());
            $this->assertSame([], $page->items());
            $this->assertNull($page->nextPageUrl());
            $this->assertSame(['count'], array_column($client->calls, 'method'));
        }
    }

    public function test_explicit_last_sort_still_continues_beyond_the_window(): void
    {
        request()->replace(['page' => '10001', 'last_sort' => '[20]']);
        $client = new FakeEsClient([], ['hits' => ['total' => 200001, 'hits' => [
            ['_id' => '21', 'sort' => [21]], ['_id' => '22', 'sort' => [22]], ['_id' => '23', 'sort' => [23]],
        ]]], 200001);
        $page = $this->autoPageBuilder($client)->autoPaginate(2);
        $this->assertSame(['21', '22'], array_column($page->items(), '_id'));
        $this->assertSame([20], $client->calls[0]['params']['body']['search_after']);
        $this->assertArrayNotHasKey('from', $client->calls[0]['params']);
        parse_str(parse_url($page->nextPageUrl(), PHP_URL_QUERY), $next);
        $this->assertSame('[22]', $next['last_sort']);
        $this->assertArrayNotHasKey('scroll_token', $next);
    }

    #[TestWith([['scroll_token' => 'expired'], false, RuntimeException::class])]
    #[TestWith([['scroll_token' => null], false, RuntimeException::class])]
    #[TestWith([['scroll_token' => 'expired', 'last_sort' => '[2]'], false, InvalidArgumentException::class])]
    #[TestWith([['scroll_token' => 'expired'], true, InvalidArgumentException::class])]
    public function test_bad_or_conflicting_tokens_never_fall_back_to_offset(
        array $input, bool $after, string $exception,
    ): void {
        request()->replace(['page' => '2'] + $input);
        $query = $this->autoPageBuilder($client = new FakeEsClient(), ['throw_exceptions' => false]);
        if ($after) {
            $query->searchAfter([2]);
        }
        $this->expectException($exception);
        try {
            $query->autoPaginate(2);
        } finally {
            $this->assertSame([], $client->calls);
        }
    }
}
