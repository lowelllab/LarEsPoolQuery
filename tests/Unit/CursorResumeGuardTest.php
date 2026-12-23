<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class CursorResumeGuardTest extends TestCase
{
    public function test_resume_snapshot_detaches_php_references_before_the_first_read_and_rewind(): void
    {
        $position = 2;
        $client = new FakeEsClient();
        $query = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true]))->orderBy('n')
            ->searchAfter([&$position])->take(2);
        $iterator = new SearchAfterIterator($query);
        $position = 6;
        $query->get();
        $iterator->rewind();
        $position = null;
        $iterator->rewind();
        foreach ($client->calls as $call) {
            $this->assertSame([2], $call['params']['body']['search_after']);
        }
    }

    public function test_cursor_that_would_round_during_json_encoding_is_rejected_without_changing_ini(): void
    {
        $previous = ini_set('serialize_precision', '3');
        try {
            $this->assertSame([0.125], SearchAfterPaginator::cursor([0.125]));
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('serialize_precision');
            SearchAfterPaginator::cursor([0.12509]);
        } finally {
            $this->assertSame('3', ini_get('serialize_precision'));
            ini_set('serialize_precision', $previous);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_integer_and_float_forms_of_the_same_sort_tuple_cannot_advance(bool $resume): void
    {
        $hits = [['_id' => 'a', 'sort' => ['A', 1.0]]];
        if (!$resume) {
            $hits[] = ['_id' => 'b', 'sort' => ['A', 1]];
        }
        $client = new FakeEsClient([], ['hits' => ['total' => 2, 'hits' => $hits]]);
        $query = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true]))
            ->orderBy('bucket')->orderBy('rank');
        if ($resume) {
            $query->searchAfter(['A', 1]);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('sort values');
        } else {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('unique sortable field');
        }
        $query->cursorPaginate(1, 1);
    }

    public function test_reused_client_buffers_cannot_move_a_delivered_cursor(): void
    {
        $boundary = 1;
        $client = new FakeEsClient([], ['hits' => ['total' => 2, 'hits' => [
            ['_id' => 'first', 'sort' => [&$boundary]], ['_id' => 'second', 'sort' => [2]],
        ]]]);
        $page = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true]))->orderBy('n')->cursorPaginate(1);
        $boundary = 8;
        $this->assertSame([1], $page->last_sort);
        $this->assertSame([1], $page->items()[0]['_sort']);
    }

    #[TestWith([9007199254740992.0, 9007199254740993])]
    #[TestWith(['18446744073709551614', '18446744073709551615'])]
    #[TestWith(['001', '1'])]
    #[TestWith([false, 0])]
    public function test_distinct_large_and_string_boundaries_stay_distinct(mixed $first, mixed $second): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 2, 'hits' => [
            ['_id' => 'a', 'sort' => [$first]], ['_id' => 'b', 'sort' => [$second]],
        ]]]);
        $page = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true]))->orderBy('n')->cursorPaginate(1);
        $this->assertTrue($page->hasMorePages());
        $this->assertSame([$first], $page->last_sort);
    }

    #[TestWith([[], true, null])]
    #[TestWith([[2], true, [7]])]
    #[TestWith([[2], true, [2]])]
    #[TestWith([[2, 3], null, [3]])]
    #[TestWith([[2, 3], true, null])]
    #[TestWith([[1, 3], true, [3]])]
    #[TestWith([[2, 3, 4], false, [4]])]
    #[TestWith([[2, 3], true, [3], 2])]
    #[TestWith([[2, "\xFF"], true, ["\xFF"]])]
    public function test_inconsistent_cached_resume_data_is_a_miss(array $ids, ?bool $more, ?array $last, int $width = 1): void
    {
        $sort = static fn ($id) => $width === 1 ? [$id] : ['A', $id];
        $client = new FakeEsClient([], ['hits' => ['total' => ['value' => 4, 'relation' => 'eq'], 'hits' => array_map(
            static fn ($id) => ['_id' => (string) $id, 'sort' => $sort($id)], [2, 3, 4],
        )]]);
        ClientCache::register($client, $cache = new Repository(new ArrayStore()));
        $query = new class($client, 'items', ['skip_bootstrap' => true]) extends QueryBuilder {
            protected function getPaginateCacheKey(int $page, int $perPage): string
            {
                return 'page';
            }
        };
        if ($width === 2) {
            $query->orderBy('bucket');
        }
        $items = array_map(static fn ($id) => ['_id' => (string) $id, '_sort' => [$id]], $ids);
        $cache->put('page', ['items' => $items, 'page' => [4, $more, $last]], 60);
        $page = $query->withCache()->orderBy('id')->searchAfter($sort(1))->cursorPaginate(2, 2);
        $this->assertSame(['2', '3'], array_column($page->items(), '_id'));
        $this->assertSame($sort(3), $page->last_sort);
        $this->assertTrue($page->hasMorePages());
        $this->assertSame(4, $page->total());
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertTrue($client->calls[0]['params']['body']['track_total_hits']);
    }
}
