<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use Lowell\EsQueryBuilder\Advanced\EsFeature;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class PointInTimeTest extends TestCase
{
    private EsClientInterface&PointInTimeClientInterface&MockObject $client;
    private PointInTime $pit;

    private function preparePit(?CapabilitiesInterface $capabilities = null): void
    {
        $this->client = $this->createMockForIntersectionOfInterfaces([
            EsClientInterface::class, PointInTimeClientInterface::class,
        ]);
        $this->pit = new PointInTime($this->client, $capabilities ?? $this->createStub(CapabilitiesInterface::class));
    }

    public function test_pages_keep_the_query_and_use_the_latest_pit_and_full_sort_cursor(): void
    {
        $body = ['query' => ['term' => ['tenant' => 7]], 'sort' => [['price' => ['order' => 'asc']]]];
        $hits = [
            ['_id' => 'a', '_source' => ['sort' => 'ignored'], 'sort' => [9, 0]],
            ['_id' => 'b', '_source' => ['price' => 9], 'sort' => [9, 1]],
            ['_id' => 'c', '_source' => ['price' => 9], 'sort' => [9, 2]],
        ];
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->once())->method('assertSupports')->with(EsFeature::POINT_IN_TIME);
        $this->preparePit($capabilities);
        $this->client->expects($this->once())->method('openPointInTime')
            ->with(['index' => 'products', 'keep_alive' => '90s'])->willReturn(['id' => 'first']);
        $requests = [];
        $this->client->expects($this->exactly(2))->method('search')->willReturnCallback(
            function (array $params) use (&$requests, $hits): array {
                $requests[] = $params;
                return count($requests) === 1
                    ? ['pit_id' => 'second', 'hits' => ['hits' => [$hits[0], $hits[1]]]]
                    : ['pit_id' => 'third', 'hits' => ['hits' => [$hits[2]]]];
            }
        );
        $this->expectClose('third');

        $this->assertSame($hits, iterator_to_array($this->pit->iterate('products', $body, 2, '90s')));
        $body['sort'][] = ['_shard_doc' => 'asc'];
        $body['size'] = 2;
        $body['track_total_hits'] = false;
        $body['pit'] = ['id' => 'first', 'keep_alive' => '90s'];
        $this->assertSame(['body' => $body, 'allow_partial_search_results' => false], $requests[0]);
        $body['pit']['id'] = 'second';
        $body['search_after'] = [9, 1];
        $this->assertSame(['body' => $body, 'allow_partial_search_results' => false], $requests[1]);
    }

    #[TestWith([[], [['_shard_doc' => 'asc']]])]
    #[TestWith([['sort' => '_shard_doc'], ['_shard_doc']])]
    #[TestWith([['sort' => ['_shard_doc' => 'desc']], [['_shard_doc' => 'desc']]])]
    #[TestWith([['sort' => 'price'], ['price', ['_shard_doc' => 'asc']]])]
    public function test_empty_page_closes_the_new_id_and_sort_has_one_tiebreaker(array $body, array $sort): void
    {
        $this->preparePit();
        $this->client->method('openPointInTime')->willReturn(['id' => 'first']);
        $this->client->expects($this->once())->method('search')->willReturnCallback(
            function (array $params) use ($sort): array {
                $this->assertSame($sort, $params['body']['sort']);
                return ['pit_id' => 'last', 'hits' => ['hits' => []]];
            }
        );
        $this->expectClose('last');
        $this->assertSame([], iterator_to_array($this->pit->iterate('products', $body)));
    }

    public function test_early_exit_releases_the_latest_pit_without_fetching_more_hits(): void
    {
        $this->preparePit();
        $this->client->method('openPointInTime')->willReturn(['id' => 'first']);
        $this->client->expects($this->once())->method('search')
            ->willReturn(['pit_id' => 'second', 'hits' => ['hits' => [['_id' => 'a', 'sort' => [0]]]]]);
        $this->expectClose('second');
        foreach ($this->pit->iterate('products', pageSize: 1) as $hit) {
            $this->assertSame('a', $hit['_id']);
            break;
        }
    }

    public function test_unconsumed_generator_performs_no_requests(): void
    {
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->never())->method('assertSupports');
        $this->preparePit($capabilities);
        $this->client->expects($this->never())->method('openPointInTime');
        $this->client->expects($this->never())->method('closePointInTime');
        $this->pit->iterate('products');
    }

    #[TestWith(['*'])]
    #[TestWith(['a,b'])]
    #[TestWith(['products', [], 0])]
    #[TestWith(['products', [], 1, '0m'])]
    #[TestWith(['products', [], 1, '60'])]
    #[TestWith(['products', ['pit' => null]])]
    #[TestWith(['products', ['size' => 5]])]
    #[TestWith(['products', ['from' => 1]])]
    #[TestWith(['products', ['search_after' => [1]]])]
    #[TestWith(['products', ['sort' => [false]]])]
    #[TestWith(['products', ['routing' => 'user']])]
    #[TestWith(['products', ['collapse' => ['field' => 'sku']]])]
    #[TestWith(['products', ['terminate_after' => 10]])]
    #[TestWith(['products', ['query' => ['bool' => ['must' => ['a'], 'should' => ['b']]]]])]
    #[TestWith(['products', ['query' => ['constant_score' => ['filter' => [
        'bool' => ['filter' => ['term' => ['tenant' => 1]], 'should' => ['term' => ['active' => true]]],
    ]]]]])]
    #[TestWith(['products', ['post_filter' => ['dis_max' => ['queries' => [
        ['bool' => ['minimum_should_match' => null, 'should' => ['term' => ['active' => true]]]],
    ]]]]])]
    public function test_invalid_requests_fail_before_opening(
        string $index,
        array $body = [],
        int $pageSize = 2,
        string $keepAlive = '1m',
    ): void {
        $this->preparePit();
        $this->client->expects($this->never())->method('openPointInTime');
        $this->expectException(InvalidArgumentException::class);
        iterator_to_array($this->pit->iterate($index, $body, $pageSize, $keepAlive));
    }

    public function test_missing_client_extension_fails_explicitly(): void
    {
        $pit = new PointInTime(new FakeEsClient(), $this->createStub(CapabilitiesInterface::class));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('PointInTimeClientInterface');
        iterator_to_array($pit->iterate('products'));
    }

    public function test_unsupported_cluster_never_opens_a_pit(): void
    {
        $capabilities = $this->createStub(CapabilitiesInterface::class);
        $capabilities->method('assertSupports')->willThrowException(new RuntimeException('Unsupported PIT'));
        $this->preparePit($capabilities);
        $this->client->expects($this->never())->method('openPointInTime');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported PIT');
        iterator_to_array($this->pit->iterate('products'));
    }

    public function test_missing_open_id_does_not_send_further_requests(): void
    {
        $this->preparePit();
        $this->client->method('openPointInTime')->willReturn(['id' => '']);
        $this->client->expects($this->never())->method('search');
        $this->client->expects($this->never())->method('closePointInTime');
        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($this->pit->iterate('products'));
    }

    public function test_partially_opened_pit_is_closed_before_any_search(): void
    {
        $this->preparePit();
        $this->client->method('openPointInTime')->willReturn(['id' => 'first', '_shards' => ['failed' => 1]]);
        $this->client->expects($this->never())->method('search');
        $this->expectClose('first');
        $this->expectException(RuntimeException::class);
        iterator_to_array($this->pit->iterate('products'));
    }

    #[TestWith([['timed_out' => true]])]
    #[TestWith([['terminated_early' => true]])]
    #[TestWith([['_shards' => ['failed' => 1]]])]
    #[TestWith([['hits' => []]])]
    #[TestWith([['hits' => ['hits' => [['sort' => [1]], ['_id' => 'missing-sort']]]]])]
    public function test_incomplete_page_throws_before_yielding_and_closes_the_latest_id(array $failure): void
    {
        $this->preparePit();
        $this->client->method('openPointInTime')->willReturn(['id' => 'first']);
        $this->client->method('search')->willReturn($failure + [
            'pit_id' => 'last', 'hits' => ['hits' => [['sort' => [1]]]],
        ]);
        $this->expectClose('last');
        $this->expectException(RuntimeException::class);
        $this->pit->iterate('products')->current();
    }

    #[TestWith([[['sort' => [0]]]])]
    #[TestWith([[['sort' => [0]], ['sort' => [1]]]])]
    public function test_stalled_cursor_throws_instead_of_looping(array $hits): void
    {
        $this->preparePit();
        $this->client->method('openPointInTime')->willReturn(['id' => 'first']);
        $this->client->expects($this->exactly(2))->method('search')->willReturn(['hits' => ['hits' => $hits]]);
        $this->expectClose('first');
        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($this->pit->iterate('products', pageSize: count($hits)));
    }

    public function test_search_error_is_preserved_even_if_close_fails(): void
    {
        $this->preparePit();
        $this->client->method('openPointInTime')->willReturn(['id' => 'first']);
        $this->client->method('search')->willThrowException(new RuntimeException('PIT expired'));
        $this->client->expects($this->once())->method('closePointInTime')->with(['body' => ['id' => 'first']])
            ->willThrowException(new RuntimeException('Close failed'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PIT expired');
        iterator_to_array($this->pit->iterate('products'));
    }

    public function test_normal_completion_reports_failure_to_close(): void
    {
        $this->preparePit();
        $this->client->method('openPointInTime')->willReturn(['id' => 'first']);
        $this->client->method('search')->willReturn(['hits' => ['hits' => []]]);
        $this->client->expects($this->once())->method('closePointInTime')
            ->with(['body' => ['id' => 'first']])->willReturn(['succeeded' => false]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('failed to close');
        iterator_to_array($this->pit->iterate('products'));
    }

    private function expectClose(string $id): void
    {
        $this->client->expects($this->once())->method('closePointInTime')
            ->with(['body' => ['id' => $id]])->willReturn(['succeeded' => true]);
    }
}
