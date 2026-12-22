<?php

declare(strict_types=1);

use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Symfony\Component\Process\Process;

/** 由 check-write-consistency.php 的独立写进程调用，使用真实过滤别名。 */
function writeDuringSwitch(DocumentClientInterface $client, string $prefix, string $mode): void
{
    $docs = new DocumentManager($client, visibility: 'searchable');
    $alias = "{$prefix}_{$mode}_write";
    $query = ['term' => ['state' => 'A']];
    // 默认批次 1,000 条，首批完成后约有 4 秒切换别名并填充旧结果。
    $options = ['requests_per_second' => 250];
    $written = match ($mode) {
        'by-update' => $docs->updateByQuery($alias, $query, ['state' => 'B'], $options)['updated'],
        'by-delete' => $docs->deleteByQuery($alias, $query, $options)['deleted'],
    };
    if ($written !== 1001) {
        throw new RuntimeException("{$mode} changed {$written} documents, expected 1001.");
    }
}

/**
 * @param callable(string): Process $start
 * @param callable(): int $hits
 */
function checkByQuerySwitch(
    EsClientInterface&IndexClientInterface&DocumentClientInterface $client,
    string $prefix,
    callable $start,
    callable $hits,
): void {
    $indices = new IndexManager($client);
    $aliases = new AliasManager($client);
    $bulk = new BulkManager($client);
    $body = [
        'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0, 'refresh_interval' => '-1'],
        'mappings' => ['properties' => [
            'rank' => ['type' => 'integer'], 'tenant' => ['type' => 'keyword'], 'state' => ['type' => 'keyword'],
        ]],
    ];
    $filter = ['filter' => ['term' => ['tenant' => 'blue']]];
    $rows = [];
    for ($rank = 1; $rank <= 1002; ++$rank) {
        // 最后一条符合请求中的 term，却在别名过滤范围外。写入物理索引会误改这条记录。
        $rows[] = ['id' => $rank, 'document' => [
            'rank' => $rank, 'tenant' => $rank === 1002 ? 'green' : 'blue', 'state' => 'A',
        ]];
    }
    $checkReads = static function (string $index, array $expected, bool $skip = false) use ($client, $hits): void {
        $query = (new QueryBuilder($client, $index, ['skip_bootstrap' => $skip]))
            ->where('state', 'term', 'A')->orderBy('rank')->take(2);
        $ids = static fn (bool $cache) => $query->withCache($cache)->get()->pluck('_id')->all();
        $before = $hits();
        $cached = $ids(true);
        $cold = $hits() === $before;
        $again = $ids(true);
        $direct = $ids(false);
        $hit = $hits() === $before + 1;
        if (!$cold || !$hit || $cached !== $expected || $again !== $direct || $direct !== $expected) {
            throw new RuntimeException("Unexpected reads for {$index}: " . json_encode(compact(
                'skip', 'cold', 'hit', 'cached', 'again', 'direct', 'expected',
            )));
        }
    };
    foreach (['by-update' => 'updated', 'by-delete' => 'deleted'] as $mode => $counter) {
        $base = "{$prefix}_{$mode}";
        $old = "{$base}_v1";
        $new = "{$base}_v2";
        $write = "{$base}_write";
        $read = "{$base}_read";
        $progress = static function () use ($client, $base, $counter): int {
            $response = $client->raw()->tasks()->list(['actions' => '*byquery', 'detailed' => true]);
            $tasks = is_array($response) ? $response : $response->asArray();
            foreach ($tasks['nodes'] ?? [] as $node) {
                foreach ($node['tasks'] as $task) {
                    if (str_contains($task['description'] ?? '', $base)) {
                        return $task['status'][$counter] ?? 0;
                    }
                }
            }
            return 0;
        };
        $created = [];
        $worker = null;
        try {
            $indices->create($old, $body + ['aliases' => [$write => $filter, $read => $filter]]);
            $created[] = $old;
            $indices->create($new, $body);
            $created[] = $new;
            if ($bulk->createMany($old, $rows, ['refresh' => true], count($rows))['errors']
                || $bulk->createMany($new, array_slice($rows, -2), ['refresh' => true])['errors']) {
                throw new RuntimeException("Incomplete {$mode} fixtures.");
            }
            $checkReads($old, ['1', '2']);
            $worker = $start($mode);
            $deadline = hrtime(true) + 15_000_000_000;
            // ES 可能在汇总首批 bulk 响应时返回 1 到 999 之间的进度。
            // 等到完整的限速间隔开始，再切换别名并验证旧缓存回填。
            while (($count = $progress()) < 1000 && $worker->isRunning() && hrtime(true) < $deadline) {
                usleep(50_000);
            }
            if ($count !== 1000) {
                throw new RuntimeException("Missed first {$mode} batch ({$count}). " . $worker->getErrorOutput());
            }
            $aliases->switchTo($write, $new);
            $checkReads($old, ['1', '2']);
            $checkReads($read, ['1', '2']);
            // 该入口不解析物理来源，必须单独失效第二个别名。
            $checkReads($read, ['1', '2'], true);
            if ($progress() !== $count) {
                throw new RuntimeException("Missed {$mode} overlap during cache refill.");
            }
            if ($worker->wait() !== 0) {
                throw new RuntimeException($worker->getErrorOutput() . $worker->getOutput());
            }
            $checkReads($old, ['1002']);
            $checkReads($read, []);
            $checkReads($read, [], true);
            $checkReads($write, ['1001']);
            echo "{$mode} switched at {$count}/1001, filtered alias and physical reads OK\n";
        } finally {
            try {
                if ($worker?->isRunning()) {
                    $worker->wait();
                }
            } finally {
                foreach ($created as $index) {
                    $indices->delete($index);
                }
            }
        }
    }
}
