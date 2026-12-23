<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Tests\TestCase;
use stdClass;

final class WriteEffectsAndCapacityTest extends TestCase
{
    private string $index;
    private DocumentManager $docs;
    private BulkManager $bulk;
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing');
        }
        $this->docs = $this->app->make(DocumentManager::class);
        $this->bulk = $this->app->make(BulkManager::class);
        $this->index = 'lowell_esqb_test_effects_' . bin2hex(random_bytes(7));
        $this->app->make(IndexManager::class)->create($this->index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
        ]);
        Telemetry::register($this->app->make(EsClientInterface::class), [
            'observer' => function (array $event): void {
                if (isset($event['write_effects'])) {
                    $this->events[] = $event;
                }
            },
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->index)) {
                $this->app->make(IndexManager::class)->delete($this->index);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_ingest_drop_and_unchanged_update_are_confirmed_but_not_applied(): void
    {
        $ingest = $this->app->make(EsClientInterface::class)->raw()->ingest();
        $ingest->putPipeline(['id' => $this->index, 'body' => ['processors' => [['drop' => new stdClass()]]]]);
        try {
            $doc = ['text' => 'private-value'];
            $effects = ['include_write_effects' => true];
            $drop = ['pipeline' => $this->index] + $effects;
            $created = $this->docs->create($this->index, 'exists', $doc);
            $this->assertArrayNotHasKey('write_effects', $created);
            $this->assertSame(1, $this->events[0]['write_effects']['created']);
            $responses = [
                'index' => $this->docs->index($this->index, 'discard-index', $doc, $drop),
                'create' => $this->docs->create($this->index, 'discard-create', $doc, $drop),
                'update' => $this->docs->update($this->index, 'exists', $doc, $effects),
            ];
            $batch = $this->bulk->execute($this->index, [
                ['action' => 'index', 'document' => $doc],
                ['action' => 'create', 'id' => 'discard-bulk', 'document' => $doc],
            ], $drop + ['max_bytes' => 256]);
            $this->assertSame(2, $batch['succeeded']);
            $this->assertSame(0, $batch['write_effects']['applied']);
            $this->assertSame(['index' => 1, 'create' => 1, 'update' => 0], $batch['write_effects']['noop_by_action']);
            $this->assertSame(['create', 'index', 'create', 'update', 'bulk'], array_column($this->events, 'operation'));
            $this->assertSame(array_fill(0, 5, true), array_column($this->events, 'write_confirmed'));
            $this->assertSame(array_column([...array_values($responses), $batch], 'write_effects'),
                array_column(array_slice($this->events, 1), 'write_effects'));
            foreach ($responses as $action => $response) {
                $this->assertSame('noop', $response['result']);
                $this->assertSame(0, $response['write_effects']['applied']);
                $this->assertSame(1, $response['write_effects']['noop_by_action'][$action]);
            }
            $this->assertFalse($this->docs->exists($this->index, 'discard-index'));
            $this->assertFalse($this->docs->exists($this->index, 'discard-create'));
            $this->assertFalse($this->docs->exists($this->index, 'discard-bulk'));
            $this->assertSame($doc, $this->docs->get($this->index, 'exists')['_source']);
            $this->assertStringNotContainsString('private-', json_encode($this->events, JSON_THROW_ON_ERROR));
        } finally {
            $ingest->deletePipeline(['id' => $this->index]);
        }
    }

    public function test_byte_and_count_limits_preserve_order_and_global_failure_offsets(): void
    {
        $doc = ['text' => "中文🍎/\n", 'num' => 1.0, 'n' => null];
        $operations = [
            ['action' => 'index', 'id' => 'a', 'document' => $doc],
            ['action' => 'create', 'id' => 'a', 'document' => ['text' => 'dup']],
            ['action' => 'delete', 'id' => 'x'],
            ['action' => 'upsert', 'id' => 'b', 'document' => ['n' => 1]],
            ['action' => 'update', 'id' => 'b', 'document' => ['n' => 1]],
            ['action' => 'delete', 'id' => 'b'],
            ['action' => 'index', 'id' => 'a', 'document' => ['text' => 'done']],
        ];
        $options = ['max_bytes' => 99, 'include_write_effects' => true, 'require_physical_index' => true];
        $batches = [];
        foreach ($this->bulk->executeBatches($this->index, $operations, $options, 2) as $i => $batch) {
            $this->assertLessThanOrEqual($options['max_bytes'], $batch['ndjson_bytes']);
            $this->assertSame($this->events[$i]['write_effects'], $batch['write_effects']);
            if ($i === 0) {
                $this->assertSame($doc, $this->docs->get($this->index, 'a')['_source']);
            }
            $batches[] = $batch;
        }
        // 第三批的 upsert 和 update 编码后分别占 60 和 39 字节，等于上限时仍可同批。
        $this->assertSame([81, 61, 99, 61], array_column($batches, 'ndjson_bytes'));
        $this->assertSame([0, 1, 3, 5], array_column($batches, 'input_offset'));
        $this->assertSame([[], [1, 2], [], []], array_column($batches, 'failed_offsets'));
        $items = array_merge(...array_column($batches, 'items'));
        $this->assertSame([201, 409, 404, 201, 200, 200, 200], array_map(
            static fn (array $item) => reset($item)['status'], $items
        ));
        $this->assertFalse($this->docs->exists($this->index, 'b'));
        $this->assertSame(['text' => 'done'], $this->docs->get($this->index, 'a')['_source']);

        // 重置样本后用汇总入口验证跨批计数，输入键不作为偏移。
        $this->docs->delete($this->index, 'a');
        $result = $this->bulk->execute($this->index, array_combine(range(20, 26), $operations), $options, 2);
        $this->assertSame([1, 2], $result['failed_offsets']);
        $this->assertSame(5, $result['succeeded']);
        $this->assertSame(2, $result['failed']);
        $this->assertSame(array_sum(array_column($batches, 'ndjson_bytes')), $result['ndjson_bytes']);
        $this->assertSame([
            'created' => 2, 'updated' => 1, 'deleted' => 1, 'noop' => 1,
            'conflicts' => 1, 'failed' => 2, 'failed_shards' => 0, 'unknown' => 0, 'applied' => 4,
            'noop_by_action' => ['index' => 0, 'create' => 0, 'update' => 1],
        ], $result['write_effects']);
    }

    public function test_generator_values_are_stored_by_id_regardless_of_batch_boundaries(): void
    {
        $rows = static function (): \Generator {
            $meta = new stdClass();
            foreach ([1, 2, 3] as $rank) {
                $meta->rank = $rank;
                yield ['id' => "object-{$rank}", 'document' => ['meta' => $meta]];
            }
            // 单独测试无对象的数组，避免对象触发的提前编码掩盖引用问题。
            foreach ([1, 2, 3] as $rank) {
                yield ['id' => "ref-{$rank}", 'document' => ['meta' => ['rank' => &$rank]]];
            }
        };

        foreach ([[1, []], [2, []], [3, []], [3, ['max_bytes' => 10000]]] as $round => [$size, $options]) {
            $result = $this->bulk->indexMany($this->index, $rows(), $options + ['include_write_effects' => true], $size);
            $this->assertSame(6, $result['succeeded']);
            $this->assertSame(6, $result['write_effects']['applied']);
            foreach (['object', 'ref'] as $kind) {
                foreach ([1, 2, 3] as $rank) {
                    $id = "{$kind}-{$rank}";
                    $doc = $this->docs->get($this->index, $id);
                    $this->assertSame($round + 1, $doc['_version']);
                    $this->assertSame($rank, $doc['_source']['meta']['rank'], "Round {$round}, id {$id}");
                }
            }
        }
    }

    public function test_oversize_operation_neither_sends_pending_rows_nor_replays_previous_batch(): void
    {
        try {
            $this->bulk->indexMany($this->index, [
                ['id' => 'a', 'document' => ['n' => 1]],
                ['id' => 'b', 'document' => ['n' => 2]],
                ['id' => 'c', 'document' => ['n' => 3]],
                ['id' => 'd', 'document' => ['text' => str_repeat('大', 100)]],
            ], ['max_bytes' => 128], 2);
            $this->fail('Oversize operation was submitted.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('offset 3 (first unsubmitted offset 2)', $error->getMessage());
        }
        $this->assertSame(['bulk'], array_column($this->events, 'operation'));
        foreach (['a', 'b'] as $id) {
            $this->assertSame(1, $this->docs->get($this->index, $id)['_version']);
        }
        foreach (['c', 'd'] as $id) {
            $this->assertFalse($this->docs->exists($this->index, $id));
        }
    }
}
