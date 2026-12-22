<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\RequestState;
use Lowell\EsQueryBuilder\Support\WriteEffects;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WriteEffectsTest extends TestCase
{
    #[TestWith(['index'])]
    #[TestWith(['create'])]
    #[TestWith(['update'])]
    public function test_confirmed_noop_is_counted_by_action_without_guessing_document_existence(string $action): void
    {
        $event = (new RequestState(0))->event($action, 0, ['result' => 'noop', '_id' => 'private-id'], null);
        $this->assertTrue($event['write_confirmed']);
        $effects = $event['write_effects'];
        $this->assertSame(0, $effects['applied']);
        $this->assertSame(1, $effects['noop']);
        $this->assertSame(1, $effects['noop_by_action'][$action]);
        $this->assertSame(1, array_sum($effects['noop_by_action']));
        $this->assertStringNotContainsString('private-', json_encode($event, JSON_THROW_ON_ERROR));
    }

    #[TestWith([409, 1, 1, 0])]
    #[TestWith([404, 1, 0, 0])]
    #[TestWith([408, 0, 0, 1])]
    #[TestWith([503, 0, 0, 1])]
    #[TestWith([0, 0, 0, 1])]
    public function test_single_write_errors_are_never_replayed_or_counted_as_applied(
        int $code, int $failed, int $conflicts, int $unknown,
    ): void {
        $events = [];
        $monitor = new RequestMonitor(['observability' => [
            'observer' => static function (array $event) use (&$events): void {
                $events[] = $event;
            },
        ]]);
        $calls = 0;
        $error = new RuntimeException('private-error', $code);
        try {
            $monitor->run('create', static function () use (&$calls, $error): never {
                ++$calls;
                throw $error;
            });
            $this->fail('Expected the original error.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($error, $thrown);
        }
        $this->assertSame(1, $calls);
        $this->assertCount(1, $events);
        $this->assertFalse($events[0]['write_confirmed']);
        $effects = $events[0]['write_effects'];
        $this->assertSame(0, $effects['applied']);
        $this->assertSame($failed, $effects['failed']);
        $this->assertSame($conflicts, $effects['conflicts']);
        $this->assertSame($unknown, $effects['unknown']);
        $this->assertStringNotContainsString('private-', json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function test_bulk_keeps_success_counts_separate_from_known_effects_and_replica_failures(): void
    {
        $ok = ['_index' => 'private-index', '_id' => 'private-id', 'status' => 200];
        $response = ['errors' => true, 'took' => 1, 'items' => [
            ['index' => ['status' => 201, 'result' => 'created', '_shards' => ['failed' => 2]] + $ok],
            ['update' => ['result' => 'updated', '_shards' => ['failed' => 1]] + $ok],
            ['delete' => ['result' => 'deleted'] + $ok],
            ['index' => ['result' => 'noop'] + $ok],
            ['create' => ['result' => 'noop'] + $ok],
            ['update' => ['result' => 'noop'] + $ok],
            ['create' => ['status' => 409, 'error' => ['reason' => 'private-error']]],
            ['delete' => ['status' => 404, 'result' => 'not_found']],
            ['index' => ['status' => 201] + $ok],
            ['index' => ['result' => 'private-result'] + $ok],
            ['delete' => ['result' => 'created'] + $ok],
        ]];
        $event = (new RequestState(0))->event('bulk', 0, $response, null);
        $this->assertSame('partial', $event['outcome']);
        $this->assertFalse($event['write_confirmed']);
        $this->assertSame(9, $event['bulk_succeeded']);
        $this->assertSame(2, $event['bulk_failed']);
        $this->assertSame([
            'created' => 1, 'updated' => 1, 'deleted' => 1, 'noop' => 3,
            'conflicts' => 1, 'failed' => 2, 'failed_shards' => 3, 'unknown' => 3,
            'applied' => 3, 'noop_by_action' => ['index' => 1, 'create' => 1, 'update' => 1],
        ], $event['write_effects']);
        $this->assertStringNotContainsString('private-', json_encode($event, JSON_THROW_ON_ERROR));
    }

    public function test_batch_aggregation_does_not_mutate_previous_results_or_double_count_shard_failures(): void
    {
        $first = (new RequestState(0))->event('update', 0, ['result' => 'created', '_shards' => ['failed' => 1]], null);
        $this->assertSame('partial', $first['outcome']);
        $this->assertFalse($first['write_confirmed']);
        $all = new WriteEffects();
        $all->merge($first['write_effects']);
        $snapshot = $all->summary();
        $all->merge(WriteEffects::document('update', ['result' => 'noop']));
        $all->merge(WriteEffects::document('delete', ['result' => 'not_found']));
        $this->assertSame(0, $snapshot['noop_by_action']['update']);
        $this->assertSame(1, $all->summary()['noop_by_action']['update']);
        $this->assertSame(1, $all->summary()['failed_shards']);
        $this->assertSame(1, $all->summary()['applied']);
        $this->assertSame(1, $all->summary()['failed']);
    }

    public function test_incomplete_bulk_response_discards_counts_including_the_valid_prefix(): void
    {
        $state = new RequestState(0);
        $body = ['errors' => false, 'took' => 1, 'items' => [
            ['index' => ['_index' => 'x', '_id' => '1', 'status' => 201, 'result' => 'created']],
        ]];
        $event = $state->event('bulk', 0, $body, null, [['index' => []], '{}', ['delete' => ['_id' => '2']]]);
        $this->assertFalse($event['write_confirmed']);
        $this->assertNull($event['write_effects']);
        $this->assertArrayNotHasKey('bulk_succeeded', $event);
        $this->assertNull($state->event('bulk', 0, null, new RuntimeException())['write_effects']);
        $this->assertArrayNotHasKey('write_effects', $state->event('search', 0, [], null));
    }

    public function test_transport_like_item_errors_do_not_prove_no_change_was_applied(): void
    {
        $event = (new RequestState(0))->event('bulk', 0, ['errors' => true, 'took' => 1, 'items' => [
            ['index' => ['status' => 408, 'error' => ['type' => 'timeout_exception']]],
            ['create' => ['status' => 503, 'error' => ['type' => 'unavailable_shards_exception']]],
            ['update' => ['status' => 409]],
        ]], null);
        $this->assertSame(3, $event['bulk_failed']);
        $this->assertSame(1, $event['write_effects']['failed']);
        $this->assertSame(2, $event['write_effects']['unknown']);
        $this->assertSame(0, $event['write_effects']['applied']);
    }
}
