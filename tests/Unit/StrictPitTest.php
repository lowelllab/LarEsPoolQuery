<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use JsonSerializable;
use Lowell\EsQueryBuilder\Advanced\EsFeature;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class StrictPitTest extends TestCase
{
    private EsClientInterface&PointInTimeClientInterface&MockObject $client;
    private PointInTime $pit;

    protected function setUp(): void
    {
        $this->client = $this->createMockForIntersectionOfInterfaces([
            EsClientInterface::class, PointInTimeClientInterface::class,
        ]);
        $this->pit = new PointInTime($this->client, $this->createStub(CapabilitiesInterface::class));
    }

    #[TestWith(['query', ['range' => ['expires' => ['gte' => 'now-1h/h']]]])]
    #[TestWith(['post_filter', ['dis_max' => ['queries' => [
        ['terms' => ['sku' => ['index' => 'lists', 'id' => '1', 'path' => 'allow']]],
    ]]]])]
    #[TestWith(['query', ['nested' => ['path' => 'items', 'query' => ['terms' => ['items.date' => ['now/d']]]]]])]
    #[TestWith(['query', ['query_string' => ['query' => 'available AND now']]])]
    #[TestWith(['query', ['function_score' => ['functions' => [['random_score' => []]]]]])]
    #[TestWith(['query', ['script' => ['script' => 'true']]])]
    #[TestWith(['query', ['unknown' => ['field' => 1]]])]
    #[TestWith(['query', ['nested' => ['path' => 'items', 'query' => ['match_all' => []], 'inner_hits' => []]]])]
    #[TestWith(['sort', [['_script' => ['script' => '1']]]])]
    #[TestWith(['sort', ['items.price' => ['nested' => ['path' => 'items']]]])]
    #[TestWith(['sort', ['date' => ['missing' => 'now+2d']]])]
    #[TestWith(['runtime_mappings', ['computed' => ['type' => 'long']]])]
    #[TestWith(['script_fields', ['value' => ['script' => ['source' => '1']]]])]
    #[TestWith(['min_score', INF])]
    public function test_dynamic_or_unchecked_body_rejected_before_open(string $key, mixed $value): void
    {
        $this->client->expects($this->never())->method('openPointInTime');
        $this->client->expects($this->never())->method('search');
        $this->expectException(InvalidArgumentException::class);
        $this->pit->iterate('items', [$key => $value], strict: true)->current();
    }

    public function test_final_builder_params_checked_even_when_search_errors_are_suppressed(): void
    {
        $this->client->expects($this->never())->method('openPointInTime');
        $this->client->expects($this->never())->method('info');
        $builder = new class($this->client, 'items', ['skip_bootstrap' => true, 'throw_exceptions' => false]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['post_filter'] = ['range' => ['expires' => ['gt' => 'now']]];
                return $params;
            }
        };
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('absolute date');
        $builder->pitIterator(strict: true)->current();
    }

    public function test_strict_export_does_not_invoke_custom_serializers(): void
    {
        $value = new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \LogicException('Unexpected serializer call.');
            }
        };
        $this->client->expects($this->never())->method('openPointInTime');
        $this->expectException(InvalidArgumentException::class);
        $this->pit->iterate('items', ['query' => ['term' => ['sku' => $value]]], strict: true)->current();
    }

    #[TestWith([['_sort' => [0]]])]
    #[TestWith([['_id' => 'A']])]
    #[TestWith([['_id' => 'A', '_sort' => [1]]])]
    public function test_strict_projection_preserves_hit_identity_and_cursor(array $row): void
    {
        $this->expectPages(['pit_id' => 'latest', 'hits' => [
            'total' => 1, 'hits' => [['_id' => 'A', 'sort' => [0]]],
        ]]);
        $builder = new class($this->client, 'items', [
            'skip_bootstrap' => true, 'capabilities' => $this->createStub(CapabilitiesInterface::class),
        ]) extends QueryBuilder {
            public array $row;

            protected function processResults(array $response)
            {
                return new \Illuminate\Support\Collection([$this->row]);
            }
        };
        $builder->row = $row;
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('preserve _id and _sort');
        $builder->pitIterator(strict: true)->current();
    }

    private function expectPages(array ...$pages): void
    {
        $this->client->expects($this->once())->method('openPointInTime')->willReturn(['id' => 'first']);
        $this->client->expects($this->exactly(count($pages)))->method('search')->willReturn(...$pages);
        $this->expectLatestClose();
    }

    private function expectLatestClose(): void
    {
        $this->client->expects($this->once())->method('closePointInTime')
            ->with(['body' => ['id' => 'latest']])->willReturn(['succeeded' => true]);
    }

    public function test_freezes_references_and_objects_counts_once_and_stops_on_a_full_page(): void
    {
        $cutoff = (object) ['gte' => '2025-01-01'];
        $sku = 'A';
        $body = ['track_total_hits' => false, 'query' => ['bool' => ['filter' => [
            ['terms' => ['sku' => [&$sku, EsFeature::POINT_IN_TIME]]],
            ['range' => ['date' => $cutoff]],
            ['match_all' => (object) []],
        ]]]];
        $this->client->expects($this->once())->method('openPointInTime')->willReturn(['id' => 'first']);
        $this->expectLatestClose();
        $page = 0;
        $this->client->expects($this->exactly(2))->method('search')->willReturnCallback(
            function (array $params) use (&$page): array {
                $body = $params['body'];
                $filters = $body['query']['bool']['filter'];
                $this->assertSame(['A', 'point_in_time'], $filters[0]['terms']['sku']);
                $this->assertSame('2025-01-01', $filters[1]['range']['date']->gte);
                $this->assertSame('{}', json_encode($filters[2]['match_all']));
                $this->assertSame($page === 0, $body['track_total_hits']);
                $this->assertSame($page === 0 ? null : [1], $body['search_after'] ?? null);
                ++$page;
                $hits = ['hits' => [['_id' => (string) $page, 'sort' => [$page]]]];
                if ($page === 1) {
                    $hits['total'] = ['value' => 2, 'relation' => 'eq'];
                }
                return ['pit_id' => $page === 1 ? 'second' : 'latest', 'hits' => $hits];
            }
        );
        $rows = $this->pit->iterate('items', $body, 1, strict: true);
        $this->assertSame('1', $rows->current()['_id']);
        $sku = 'B';
        $cutoff->gte = 'now';
        $rows->next();
        $this->assertSame('2', $rows->current()['_id']);
        $rows->next();
        $this->assertFalse($rows->valid());
    }

    #[TestWith([null, 1])]
    #[TestWith([['value' => 1, 'relation' => 'gte'], 1])]
    #[TestWith([-1, 0])]
    #[TestWith([0, 1])]
    #[TestWith([2, 1])]
    #[TestWith([1, 2])]
    #[TestWith([2, 2, true])]
    public function test_bad_first_page_fails_before_yield_and_closes_latest_id(mixed $total, int $count, bool $missingId = false): void
    {
        $hits = [];
        for ($i = 0; $i < $count; ++$i) {
            $hits[] = ['_id' => (string) $i, 'sort' => [$i]];
        }
        if ($missingId) {
            unset($hits[1]['_id']);
        }
        $this->expectPages(['pit_id' => 'latest', 'hits' => compact('total', 'hits')]);
        $this->expectException(UnexpectedValueException::class);
        $this->pit->iterate('items', pageSize: 2, strict: true)->current();
    }

    public function test_premature_end_of_results_is_an_export_error(): void
    {
        $this->expectPages(
            ['hits' => ['total' => 2, 'hits' => [['_id' => '0', 'sort' => [0]]]]],
            ['pit_id' => 'latest', 'hits' => ['hits' => []]],
        );
        $rows = $this->pit->iterate('items', pageSize: 1, strict: true);
        $this->assertSame('0', $rows->current()['_id']);
        $this->expectException(UnexpectedValueException::class);
        $rows->next();
    }

    #[TestWith([[], [1, 2], [1, 4]])]
    #[TestWith([['sort' => '_shard_doc'], [1, 2], [4, 3]])]
    #[TestWith([['sort' => ['_shard_doc' => 'asc']], [1, 2], ['2', 3]])]
    #[TestWith([['sort' => [['_shard_doc' => ['order' => 'desc']]]], [5, 4], [6, 3]])]
    public function test_wrong_shard_doc_order_rejects_the_whole_page_and_closes_the_latest_pit(
        array $body, array $first, array $second,
    ): void {
        $hits = static fn (array $values) => array_map(
            static fn ($value) => ['_id' => (string) $value, 'sort' => [$value]], $values
        );
        $this->expectPages(
            ['hits' => ['total' => 4, 'hits' => $hits($first)]],
            ['pit_id' => 'latest', 'hits' => ['hits' => $hits($second)]],
        );
        $rows = $this->pit->iterate('items', $body, 2, strict: true);
        $this->assertSame([$first[0]], $rows->current()['sort']);
        $rows->next();
        $this->assertSame([$first[1]], $rows->current()['sort']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('_shard_doc');
        $rows->next();
    }

    #[TestWith([null])]
    #[TestWith([false])]
    #[TestWith([-1])]
    #[TestWith([1.5])]
    #[TestWith(['2e3'])]
    public function test_invalid_shard_doc_is_not_a_valid_start_boundary(mixed $value): void
    {
        $this->expectPages(['pit_id' => 'latest', 'hits' => [
            'total' => 1, 'hits' => [['_id' => 'A', 'sort' => [$value]]],
        ]]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('_shard_doc');
        $this->pit->iterate('items', strict: true)->current();
    }

    #[TestWith([[], [[0], [9], ['10'], ['9223372036854775806'], ['9223372036854775807']]])]
    #[TestWith([['sort' => ['_shard_doc' => 'desc']], [[11], [10], [9], [0]]])]
    #[TestWith([['sort' => ['price' => 'desc']], [[9, 5], [1, 1], [null, 2]]])]
    public function test_shard_doc_comparison_respects_direction_and_is_not_applied_to_business_sorts(
        array $body, array $values,
    ): void {
        $hits = array_map(static fn ($sort) => ['_id' => 'A', 'sort' => $sort], $values);
        $this->expectPages(['pit_id' => 'latest', 'hits' => ['total' => count($hits), 'hits' => $hits]]);
        $this->assertSame($hits, iterator_to_array($this->pit->iterate('items', $body, strict: true)));
    }
}
