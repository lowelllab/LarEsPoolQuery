<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Fiber;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class StrictExportTest extends TestCase
{
    private string $index;
    private string $list;
    private DocumentManager $docs;
    private QueryBuilder $query;
    private PointInTime $pit;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_export_' . bin2hex(random_bytes(7));
        $settings = ['number_of_shards' => 1, 'number_of_replicas' => 0];
        $indices->create($index, [
            'settings' => $settings,
            'mappings' => ['properties' => [
                'sku' => ['type' => 'keyword'], 'rank' => ['type' => 'integer'], 'until' => ['type' => 'date'],
            ]],
        ]);
        $this->index = $index;
        $indices->create($index . '_list', ['settings' => $settings]);
        $this->list = $index . '_list';
        $this->docs = $this->app->make(DocumentManager::class);
        $this->docs->create($this->list, 'batch', ['allowed' => ['A', 'B', 'C']], ['refresh' => true]);
        $rows = [];
        foreach (['B' => 10, 'C' => 20, 'A' => 10, 'D' => 30] as $sku => $rank) {
            $rows[] = ['id' => 'item-' . $sku, 'document' => ['sku' => $sku, 'rank' => $rank, 'until' => '2099-01-01']];
        }
        $response = $this->app->make(BulkManager::class)->createMany($index, $rows, ['refresh' => true]);
        $this->assertSame(4, $response['succeeded']);
        $this->query = (new QueryBuilder($this->app->make(EsClientInterface::class), $index))
            ->orderBy('rank')->orderBy('sku');
        $this->pit = $this->app->make(PointInTime::class);
    }

    protected function tearDown(): void
    {
        try {
            try {
                if (isset($this->list)) {
                    $this->app->make(IndexManager::class)->delete($this->list);
                }
            } finally {
                if (isset($this->index)) {
                    $this->app->make(IndexManager::class)->delete($this->index);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    private function lookup(): array
    {
        return ['index' => $this->list, 'id' => 'batch', 'path' => 'allowed'];
    }

    public function test_suspended_reads_project_their_own_fields_after_another_fiber_changes_the_builder(): void
    {
        $client = $this->app->make(EsClientInterface::class);
        $previous = Telemetry::forClient($client);
        Telemetry::register($client, ['observer' => static function (array $event): void {
            // 真实搜索已经返回，构建器尚未执行 processResults()。
            if ($event['operation'] === 'search' && Fiber::getCurrent() !== null) {
                Fiber::suspend('searched');
            }
        }]);
        try {
            foreach (['uncached', 'cached', 'scroll'] as $mode) {
                $query = (clone $this->query)->withCache($mode === 'cached')->select('sku as original');
                $read = new Fiber(static fn () => $mode === 'scroll'
                    ? $query->scrollPaginate(4, '1m', static fn ($id) => null)->items()
                    : $query->get()->all());
                $this->assertSame('searched', $read->start(), $mode);
                $query->select('sku as later');
                $read->resume();
                $rows = $read->getReturn();
                $this->assertSame(['item-A', 'item-B', 'item-C', 'item-D'], array_column($rows, '_id'));
                $this->assertSame(['A', 'B', 'C', 'D'], array_column($rows, 'original'));
                $this->assertSame([], array_column($rows, 'later'));
                if ($mode === 'cached') {
                    $query->select('sku as original');
                    $this->assertSame($rows, $query->get()->all());
                }
            }
        } finally {
            Telemetry::register($client, $previous);
        }
    }

    public function test_strict_mode_rejects_dynamic_inputs_before_opening_the_snapshot(): void
    {
        $operations = [];
        Telemetry::register($this->app->make(EsClientInterface::class), [
            'observer' => static function (array $event) use (&$operations): void {
                if (in_array($event['operation'], ['openPointInTime', 'search'], true)) {
                    $operations[] = $event['operation'];
                }
            },
        ]);
        $byList = (clone $this->query)->whereIn('sku', $this->lookup());
        $byTime = (clone $this->query)->where('until', '>', 'now');
        foreach ([
            'builder lookup' => fn () => $byList->pitIterator(1, strict: true),
            'builder date' => fn () => $byTime->pitIterator(1, strict: true),
            'raw post_filter' => fn () => $this->pit->iterate($this->index, [
                'post_filter' => ['terms' => ['sku' => $this->lookup()]],
            ], 1, strict: true),
            'raw date' => fn () => $this->pit->iterate($this->index, [
                'query' => ['constant_score' => ['filter' => ['range' => ['until' => ['gt' => 'now/d']]]]],
            ], 1, strict: true),
        ] as $case => $export) {
            try {
                $export()->current();
                $this->fail("Strict PIT accepted {$case}.");
            } catch (InvalidArgumentException) {
                $this->assertSame([], $operations, $case);
            }
        }

        // 普通遍历仍可使用外部名单，同时确认探针确实能捕获 PIT 与搜索请求。
        $rows = iterator_to_array($byList->pitIterator(1));
        $this->assertSame(['item-A', 'item-B', 'item-C'], array_column($rows, '_id'));
        $this->assertContains('openPointInTime', $operations);
        $this->assertContains('search', $operations);
    }

    public function test_fixed_values_and_dates_keep_both_exports_stable_when_list_and_index_change(): void
    {
        $allowed = $this->docs->get($this->list, 'batch')['_source']['allowed'];
        $cutoff = '2025-01-01T00:00:00Z';
        $query = (clone $this->query)->whereIn('sku', $allowed)->where('until', '>', $cutoff)->select('sku as code');
        $projected = $query->pitIterator(1, strict: true);
        $raw = $this->pit->iterate($this->index, [
            'query' => ['terms' => ['sku' => $allowed]],
            'post_filter' => ['range' => ['until' => ['gt' => $cutoff]]],
            '_source' => ['sku'],
            'sort' => ['rank', 'sku'],
        ], 1, strict: true);
        $this->assertSame('item-A', $projected->current()['_id']);
        $this->assertSame('item-A', $raw->current()['_id']);

        // 两个快照均已交付第一页。更新名单，移动同分记录 B，再删除尚未读到的 C。
        $this->docs->update($this->list, 'batch', ['allowed' => ['A', 'D']], ['refresh' => true]);
        $this->docs->update($this->index, 'item-B', ['rank' => 99]);
        $this->docs->delete($this->index, 'item-C', ['refresh' => true]);

        $rows = iterator_to_array($projected, false);
        $hits = iterator_to_array($raw, false);
        $this->assertCount(3, $rows);
        $this->assertCount(3, $hits);
        foreach ([[10, 'A'], [10, 'B'], [20, 'C']] as $i => [$rank, $sku]) {
            $this->assertSame('item-' . $sku, $rows[$i]['_id']);
            $this->assertSame('item-' . $sku, $hits[$i]['_id']);
            $this->assertSame($sku, $rows[$i]['code']);
            $this->assertArrayNotHasKey('sku', $rows[$i]);
            $this->assertArrayNotHasKey('rank', $rows[$i]);
            $this->assertSame(['sku' => $sku], $hits[$i]['_source']);
            // _shard_doc 属于各自的 PIT，跨快照只对账业务排序值。
            foreach ([$rows[$i]['_sort'], $hits[$i]['sort']] as $sort) {
                $this->assertCount(3, $sort);
                $this->assertSame([$rank, $sku], array_slice($sort, 0, 2));
            }
        }

        $this->assertSame([10, 99], $query->get(['rank'])->pluck('rank')->all());
        $current = (clone $this->query)->whereIn('sku', $this->lookup())->pitIterator(1);
        $this->assertSame(['item-A', 'item-D'], array_column(iterator_to_array($current), '_id'));
    }
}
