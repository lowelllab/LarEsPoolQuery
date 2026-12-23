<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\RequestState;
use Lowell\EsQueryBuilder\Support\BulkItem;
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
        $this->assertSame(3, $event['failed_shards']);
        $this->assertSame([
            'created' => 1, 'updated' => 1, 'deleted' => 1, 'noop' => 3,
            'conflicts' => 1, 'failed' => 2, 'failed_shards' => 3, 'unknown' => 3,
            'applied' => 3, 'noop_by_action' => ['index' => 1, 'create' => 1, 'update' => 1],
        ], $event['write_effects']);
        $this->assertStringNotContainsString('private-', json_encode($event, JSON_THROW_ON_ERROR));
    }

    #[TestWith([['total' => 2, 'successful' => 1, 'failed' => 1], 1, 'partial'])]
    #[TestWith([['failures' => [['reason' => 'private-reason']]], null, 'partial'])]
    #[TestWith([['failed' => 0], 0, 'success'])]
    #[TestWith([[], null, 'success'])]
    public function test_bulk_and_single_use_the_same_shard_confirmation_without_losing_applied_writes(
        array $shards, ?int $failed, string $outcome,
    ): void {
        $item = ['status' => 200, '_index' => 'private-index', '_id' => 'private-id', 'result' => 'updated', '_shards' => $shards];
        $state = new RequestState(0);
        $single = $state->event('update', 0, $item, null);
        $bulk = $state->event('bulk', 0, ['errors' => false, 'took' => 1, 'items' => [['update' => $item]]], null);
        $this->assertSame($outcome, $bulk['outcome']);
        $this->assertSame($failed, $bulk['failed_shards']);
        $this->assertSame('success', $bulk['transport_outcome']);
        $this->assertSame(1, $bulk['bulk_succeeded']);
        $this->assertSame(0, $bulk['bulk_failed']);
        $this->assertSame(1, $bulk['write_effects']['applied']);
        $this->assertSame($failed ?? 0, $bulk['write_effects']['failed_shards']);
        $this->assertSame($outcome === 'success', $bulk['write_confirmed']);
        foreach (['outcome', 'error_type', 'write_confirmed', 'failed_shards', 'write_effects'] as $field) {
            $this->assertSame($single[$field], $bulk[$field], $field);
        }
        $this->assertStringNotContainsString('private-', json_encode($bulk, JSON_THROW_ON_ERROR));
    }

    #[TestWith([[]])]
    #[TestWith([['result' => 'created']])]
    public function test_success_status_without_a_trustworthy_result_does_not_confirm_a_write(array $extra): void
    {
        $state = new RequestState(0);
        $item = $extra + ['status' => 200, '_index' => 'x', '_id' => '1'];
        $body = ['errors' => false, 'took' => 1, 'items' => [['delete' => $item]]];
        $bulk = $state->event('bulk', 0, $body, null);
        $this->assertSame(1, $bulk['bulk_succeeded']);
        $this->assertSame(0, $bulk['bulk_failed']);
        foreach ([$bulk, $state->event('delete', 0, $item, null)] as $event) {
            $this->assertSame('failure', $event['outcome']);
            $this->assertSame('invalid_response', $event['error_type']);
            $this->assertFalse($event['write_confirmed']);
            $this->assertSame(1, $event['write_effects']['unknown']);
        }
        $body['items'][] = ['delete' => ['status' => 200, '_index' => 'x', '_id' => '2', 'result' => 'deleted']];
        $mixed = $state->event('bulk', 0, $body, null);
        $this->assertSame('partial', $mixed['outcome']);
        $this->assertFalse($mixed['write_confirmed']);
        $this->assertSame(1, $mixed['write_effects']['applied']);
        $this->assertSame(1, $mixed['write_effects']['unknown']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_unknown_effect_callback_is_independent_of_optional_write_metrics(bool $collect): void
    {
        $body = ['errors' => true, 'took' => 1, 'items' => [
            ['delete' => ['status' => 503, '_index' => 'a']],
            ['update' => ['status' => 408]],
            ['create' => ['status' => 200, 'timed_out' => true, 'result' => 'created', '_index' => 'b']],
            ['index' => ['status' => 201, 'error' => ['reason' => 'private-error'], '_index' => 'c']],
            ['delete' => ['status' => 404, 'result' => 'not_found']],
            ['create' => ['status' => 409]],
            ['index' => ['status' => 400]],
            ['index' => ['status' => 429]],
            ['delete' => ['status' => 200, '_index' => 'd', '_id' => '1']],
        ]];
        $effects = $collect ? new WriteEffects() : null;
        $unknown = $written = [];
        $failed = BulkItem::inspect($body, null,
            onSuccess: static function (string $name) use (&$written): void {
                $written[] = $name;
            },
            effects: $effects,
            onUnknown: static function (?string $name) use (&$unknown): void {
                $unknown[] = $name;
            },
        );
        $this->assertSame(8, $failed);
        $this->assertSame(['a', null, 'b', 'c', 'd'], $unknown);
        $this->assertSame(['d'], $written);
        if ($collect) {
            $this->assertSame(4, $effects->summary()['failed']);
            $this->assertSame(5, $effects->summary()['unknown']);
        }
    }

    public function test_explicit_item_timeout_overrides_2xx_without_an_error(): void
    {
        $body = ['errors' => false, 'took' => 1, 'items' => [
            ['update' => ['status' => 200, '_index' => 'x', '_id' => '1', 'result' => 'updated', 'timed_out' => true]],
        ]];
        $event = (new RequestState(0))->event('bulk', 0, $body, null);
        $this->assertFalse($event['write_confirmed']);
        $this->assertSame('timeout', $event['error_type']);
        $this->assertSame(['timeout' => 1], $event['bulk_failure_types']);
        $this->assertSame(1, $event['bulk_failed']);
        $this->assertSame(0, $event['write_effects']['applied']);
        $this->assertSame(1, $event['write_effects']['unknown']);
    }

    public function test_timed_out_batch_does_not_discard_explicitly_reported_effects(): void
    {
        $event = (new RequestState(0))->event('bulk', 0, [
            'errors' => false, 'took' => 1, 'timed_out' => true,
            'items' => [['delete' => ['status' => 200, '_index' => 'x', '_id' => '1', 'result' => 'deleted']]],
        ], null);
        $this->assertSame('partial', $event['outcome']);
        $this->assertSame('timeout', $event['error_type']);
        $this->assertFalse($event['write_confirmed']);
        $this->assertSame(1, $event['write_effects']['applied']);
    }

    public function test_external_single_write_cannot_confirm_a_conflict_even_with_a_valid_result(): void
    {
        $event = (new RequestState(0))->event('index', 0, ['status' => 409, 'result' => 'created'], null);
        $this->assertFalse($event['write_confirmed']);
        $this->assertSame('failure', $event['outcome']);
        $this->assertSame(1, $event['write_effects']['conflicts']);
        $this->assertSame(0, $event['write_effects']['applied']);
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
        $this->assertSame(1, $all->reportedShardFailures());
        $this->assertTrue($all->hasPartialShards());
        $this->assertSame(1, $all->summary()['applied']);
        $this->assertSame(1, $all->summary()['failed']);
    }

    public function test_incomplete_bulk_response_discards_counts_including_the_valid_prefix(): void
    {
        $state = new RequestState(0);
        $body = ['errors' => false, 'took' => 1, 'items' => [
            ['index' => ['_index' => 'x', '_id' => '1', 'status' => 201, 'result' => 'created', '_shards' => ['failed' => 1]]],
        ]];
        $event = $state->event('bulk', 0, $body, null, [['index' => []], '{}', ['delete' => ['_id' => '2']]]);
        $this->assertFalse($event['write_confirmed']);
        $this->assertNull($event['write_effects']);
        $this->assertNull($event['failed_shards']);
        $this->assertSame('failure', $event['outcome']);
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
