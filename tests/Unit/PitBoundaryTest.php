<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class PitBoundaryTest extends TestCase
{
    private function snapshot(array $first, array $second, ?int $secondTotal = null): PointInTime
    {
        $client = $this->createMockForIntersectionOfInterfaces([
            EsClientInterface::class, PointInTimeClientInterface::class,
        ]);
        $hits = static fn ($sorts) => array_map(static fn ($sort) => ['_id' => 'shared', 'sort' => $sort], $sorts);
        $response = ['hits' => $hits($second)];
        if ($secondTotal !== null) {
            $response['total'] = ['value' => $secondTotal, 'relation' => 'eq'];
        }
        $client->expects($this->once())->method('openPointInTime')->willReturn(['id' => 'first']);
        $client->expects($this->exactly(2))->method('search')->willReturn(
            ['pit_id' => 'second', 'hits' => ['total' => count($first) + count($second), 'hits' => $hits($first)]],
            ['pit_id' => 'latest', 'hits' => $response],
        );
        $client->expects($this->once())->method('closePointInTime')
            ->with(['body' => ['id' => 'latest']])->willReturn(['succeeded' => true]);
        return new PointInTime($client, $this->createStub(CapabilitiesInterface::class));
    }

    #[TestWith([['rank'], [[3, 6], [3, 8]], [[3, 7]]])]
    #[TestWith([['rank'], [[3, 6], [3, 8]], [[3.0, 7]]])]
    #[TestWith([['rank'], [[3, 6], [3, 8]], [[4, 1], [4, null]]])]
    #[TestWith([['rank'], [[3, 6], [3, 8]], [[4, 1], [5, '6']]])]
    #[TestWith([['rank'], [[3, 6], [3, 8]], [[4, 1], [5, '1']]])]
    #[TestWith([['rank', ['_shard_doc' => ['order' => 'desc']]], [[null, 9], [null, 7]], [[null, 8]]])]
    #[TestWith([[['_shard_doc' => 'desc'], 'rank'], [[9, 'a', 9], [7, 'b', 7]], [[8, 'c', 8]]])]
    #[TestWith([[['_shard_doc' => 'desc'], 'rank'], [[9, 'a', 9], [7, 'b', 7]], [[6, 'c', 8]]])]
    #[TestWith([[], [[2], [4]], [[1]], false])]
    public function test_corrupt_cursor_rejects_entire_page_and_releases_latest_id(
        array $sort, array $first, array $second, bool $strict = true,
    ): void {
        $pit = $this->snapshot($first, $second);
        $rows = $pit->iterate('items', ['sort' => $sort], count($first), strict: $strict);
        $this->assertSame($first[0], $rows->current()['sort']);
        $rows->next();
        $this->assertSame($first[1], $rows->current()['sort']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('_shard_doc');
        $rows->next();
    }

    public function test_later_exact_total_must_match_the_first_count_even_when_the_page_is_full(): void
    {
        $pit = $this->snapshot([[1]], [[2]], 3);
        $rows = $pit->iterate('items', pageSize: 1, strict: true);
        $this->assertSame([1], $rows->current()['sort']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('total');
        $rows->next();
    }

    public function test_plain_pit_honours_descending_directions_wrapped_in_collection_options(): void
    {
        $pit = $this->snapshot([[2], [1]], [[0]]);
        $rows = $pit->iterate('items', ['sort' => ['_shard_doc' => collect(['order' => 'desc'])]], 2);
        $this->assertSame([[2], [1], [0]], array_column(iterator_to_array($rows), 'sort'));
    }

    public function test_invalid_shard_doc_direction_does_not_open_a_pit(): void
    {
        $client = $this->createMockForIntersectionOfInterfaces([
            EsClientInterface::class, PointInTimeClientInterface::class,
        ]);
        $client->expects($this->never())->method('openPointInTime');
        $pit = new PointInTime($client, $this->createStub(CapabilitiesInterface::class));
        $this->expectException(\InvalidArgumentException::class);
        $pit->iterate('items', ['sort' => ['_shard_doc' => 'invalid']])->current();
    }

    public function test_reused_sort_buffers_cannot_move_pit_boundaries_while_the_consumer_is_suspended(): void
    {
        $doc = 7;
        $pit = $this->snapshot([[&$doc]], [[8]]);
        $rows = $pit->iterate('items', [], 1, strict: true);
        $first = $rows->current();
        $doc = 9;
        $rows->next();
        $this->assertSame([7], $first['sort']);
        $this->assertSame([8], $rows->current()['sort']);
        $rows->next();
        $this->assertFalse($rows->valid());
    }

    public function test_an_explicit_non_final_shard_doc_keeps_the_full_es_cursor(): void
    {
        $client = $this->createMockForIntersectionOfInterfaces([
            EsClientInterface::class, PointInTimeClientInterface::class,
        ]);
        $client->expects($this->once())->method('openPointInTime')->willReturn(['id' => 'first']);
        $calls = [];
        $client->expects($this->exactly(2))->method('search')->willReturnCallback(
            static function ($params) use (&$calls): array {
                $calls[] = $params['body'];
                $sort = count($calls) === 1 ? [4294967296, 0, 4294967296] : [1, 1, 1];
                return ['hits' => ['total' => 2, 'hits' => [['_id' => 'a', 'sort' => $sort]]]];
            }
        );
        $client->expects($this->once())->method('closePointInTime')->willReturn(['succeeded' => true]);
        $pit = new PointInTime($client, $this->createStub(CapabilitiesInterface::class));
        $sort = [['_shard_doc' => 'desc'], 'rank'];
        $this->assertCount(2, iterator_to_array($pit->iterate('items', ['sort' => $sort], 1, strict: true)));
        $this->assertSame([...$sort, ['_shard_doc' => 'asc']], $calls[0]['sort']);
        $this->assertSame([4294967296, 0, 4294967296], $calls[1]['search_after']);
    }

    public function test_equal_ids_and_lower_shard_numbers_in_different_business_groups_are_valid(): void
    {
        $first = [[10, 'B', '9223372036854775806'], [10, 'B', '9223372036854775807']];
        $second = [[10, 'A', 3], [9, 'A', 0]];
        $pit = $this->snapshot($first, $second);
        $sort = [['price' => 'desc'], ['name' => 'desc']];
        $rows = iterator_to_array($pit->iterate('items', ['sort' => $sort], 2, strict: true));
        $this->assertSame([...$first, ...$second], array_column($rows, 'sort'));
    }
}
