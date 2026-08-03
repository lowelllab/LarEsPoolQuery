<?php

declare(strict_types=1);

namespace Examples\Reindex;

/**
 * 日更全量重建编排骨架（宿主伪代码，非 autoload）。
 *
 * Laravel 落地要点：
 * - Cache::lock($config['lock_key'], $ttl)
 * - 每个 id 区间 dispatch ReindexChunkJob（queue）
 * - Bus::batch(...)->then(fn => finalize)：优先用 batch 回调替代本文件的轮询
 */
final class ReindexOrchestrator
{
    /**
     * @param array<string,mixed> $config 见 config.example.php
     * @param callable():array{min:int,max:int,count:int} $mysqlBounds
     * @param callable(ReindexChunkJob $job): void $dispatchChunk
     * @param callable(string $runId): array{done:bool,failed:int} $chunkProgress
     * @param callable(string $message): void $alert
     */
    public function __construct(
        private array $config,
        private IndexManager $indexes,
        private AliasSwitcher $aliases,
        private ReindexGate $gate,
        private $mysqlBounds,
        private $dispatchChunk,
        private $chunkProgress,
        private $alert,
    ) {
    }

    /**
     * @param array{settings?:array,mappings?:array} $indexBody
     * @return array{ok:bool,run_id:string,index?:string,reason?:string}
     */
    public function run(array $indexBody): array
    {
        $runId = $this->newRunId();
        $prefix = (string) $this->config['index_prefix'];
        $alias = (string) $this->config['alias'];
        $newIndex = $prefix . $runId;

        // 先确认有数据可灌，再建索引，避免空跑留下孤儿索引
        $bounds = ($this->mysqlBounds)();
        if ((int) $bounds['count'] === 0) {
            ($this->alert)('reindex aborted, empty dataset: ' . $runId);

            return ['ok' => false, 'run_id' => $runId, 'reason' => 'empty'];
        }

        $this->indexes->create(
            $newIndex,
            $indexBody,
            (array) $this->config['build_settings'],
        );

        $span = max(1, (int) $this->config['id_range_span']);
        $from = (int) $bounds['min'];
        $max = (int) $bounds['max'];

        for ($start = $from; $start <= $max; $start += $span) {
            $job = new ReindexChunkJob(
                runId: $runId,
                targetIndex: $newIndex,
                idFrom: $start,
                idToExclusive: min($start + $span, $max + 1),
                mysqlChunkSize: (int) $this->config['mysql_chunk_size'],
                esBulkSize: (int) $this->config['es_bulk_size'],
            );
            ($this->dispatchChunk)($job);
        }

        $wait = $this->awaitChunks($runId);
        if (!$wait['ok']) {
            ($this->alert)('reindex chunks not finished: ' . $wait['reason'] . ' run=' . $runId);

            return ['ok' => false, 'run_id' => $runId, 'index' => $newIndex, 'reason' => $wait['reason']];
        }

        $this->indexes->putSettings($newIndex, (array) $this->config['live_settings']);
        $this->indexes->refresh($newIndex);

        $gate = $this->gate->validate($newIndex);
        if (!$gate['ok']) {
            ($this->alert)('reindex gate failed: ' . ($gate['reason'] ?? 'unknown') . ' run=' . $runId);

            return ['ok' => false, 'run_id' => $runId, 'index' => $newIndex, 'reason' => $gate['reason'] ?? 'gate'];
        }

        $this->aliases->switchTo($alias, $newIndex);
        $this->cleanupOldIndexes($alias, $newIndex);

        return ['ok' => true, 'run_id' => $runId, 'index' => $newIndex];
    }

    /**
     * 等待全部 chunk 完成：必须有超时与失败终止，否则 worker 会被永久占住。
     *
     * @return array{ok:bool,reason:string}
     */
    private function awaitChunks(string $runId): array
    {
        $timeout = (int) $this->config['wait_timeout_seconds'];
        $pollMs = max(200, (int) $this->config['wait_poll_ms']);
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            $progress = ($this->chunkProgress)($runId);
            if (($progress['failed'] ?? 0) > 0) {
                return ['ok' => false, 'reason' => 'chunk_failed'];
            }
            if (!empty($progress['done'])) {
                return ['ok' => true, 'reason' => ''];
            }
            usleep($pollMs * 1000);
        }

        return ['ok' => false, 'reason' => 'timeout'];
    }

    /**
     * 只清理「曾成功切过别名」的历史索引，失败索引保留给运维排查。
     */
    private function cleanupOldIndexes(string $alias, string $newIndex): void
    {
        $keepN = max(1, (int) $this->config['keep_n']);
        $history = $this->indexes->listIndexesWithAlias(AliasSwitcher::historyAlias($alias));
        $live = $this->aliases->indexesFor($alias);

        // 名称含 YmdHis，字典序即时间序；保留最新 keep_n 个
        sort($history);
        $stale = array_slice($history, 0, max(0, count($history) - $keepN));

        foreach ($stale as $index) {
            if ($index === $newIndex || in_array($index, $live, true)) {
                continue;
            }
            $this->indexes->delete($index);
        }
    }

    private function newRunId(): string
    {
        // 加随机后缀，避免同秒重跑撞索引名（互斥仍由宿主 Cache::lock 保证）
        return date('YmdHis') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
    }
}
