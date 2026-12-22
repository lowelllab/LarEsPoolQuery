<?php

declare(strict_types=1);

use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Symfony\Component\Process\Process;

/** 仅通过本轮临时目录同步读写进程，避免用定时延迟猜测 ES 进度。 */
function waitForMetadataMarker(string $path, ?Process $worker = null): bool
{
    $deadline = hrtime(true) + 30_000_000_000;
    while (!is_file($path)) {
        if (hrtime(true) >= $deadline || ($worker && !$worker->isRunning())) {
            return false;
        }
        usleep(5_000);
    }
    return true;
}

/** check-write-consistency.php 写进程，只在首次物理身份预检返回后暂停。 */
function writeMetadata(EsClientInterface&IndexClientInterface $client, string $prefix, string $dir, string $mode): void
{
    $index = "{$prefix}_{$mode}";
    $released = $mode === 'mapping-evicted';
    if (!$released) {
        $paused = false;
        Telemetry::register($client, ['observer' => static function (array $event) use (
            &$paused, &$released, $dir, $mode,
        ): void {
            if (!$paused && $event['operation'] === 'getIndex' && $event['outcome'] === 'success') {
                $paused = true;
                $released = touch("{$dir}/{$mode}-ready") && waitForMetadataMarker("{$dir}/{$mode}-continue");
            }
        }]);
    }
    $indices = new IndexManager($client);
    if ($mode === 'settings-race') {
        $indices->putSettings($index, ['refresh_interval' => '23s']);
    } else {
        $indices->putMapping($index, ['properties' => [
            'name' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]],
        ]]);
    }
    // 观测器中的异常会被隔离，必须在请求外再次确认同步成功。
    verifyWrite($released, "Missed {$mode} metadata barrier.");
}

/**
 * @param callable(string): Process $start
 * @param callable(Process): void $join
 */
function checkMetadataSwitch(
    EsClientInterface&IndexClientInterface&DocumentClientInterface $client,
    Repository $cache,
    string $prefix,
    string $dir,
    callable $start,
    callable $join,
): void {
    $indices = new IndexManager($client);
    $aliases = new AliasManager($client);
    $docs = new DocumentManager($client, defaultRefresh: true);
    foreach (['mapping-race', 'settings-race', 'mapping-evicted'] as $mode) {
        $index = "{$prefix}_{$mode}";
        $evict = $mode === 'mapping-evicted';
        $target = $evict ? $index : "{$index}_read";
        $key = QueryCacheManager::mappingKey($index);
        $worker = null;
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => ['name' => ['type' => 'text']]],
        ]);
        try {
            $docs->index($index, 1, ['name' => 'blue red']);
            if ($evict) {
                $cache->forget($key);
                verifyWrite(!$cache->has($key), 'Initial mapping key still present.');
            } else {
                $worker = $start($mode);
                verifyWrite(waitForMetadataMarker("{$dir}/{$mode}-ready", $worker),
                    "Missing {$mode} preflight. " . $worker->getErrorOutput());
                $aliases->add($target, $index);
            }
            // 禁用结果缓存，强制根据真实命中判断复用的进程内 Mapping 是否正确。
            $reader = new QueryBuilder($client, $target, ['cache_enabled' => false]);
            $before = $reader->newQuery()->where('name', 'like', 'red%');
            verifyWrite(!str_contains($before->toDslJson(), '"name.keyword"')
                && $before->get()->pluck('_id')->all() === ['1'], "Unexpected {$mode} warmup.");
            if ($evict) {
                $join($start($mode));
                verifyWrite($cache->forget($key) && !$cache->has($key), 'Failed to evict published mapping key.');
            } else {
                $generation = QueryCacheManager::mappingGeneration($target, $cache, true);
                verifyWrite(touch("{$dir}/{$mode}-continue"), "Could not release {$mode} writer.");
                $join($worker);
                verifyWrite(QueryCacheManager::mappingGeneration($target, $cache, true) !== $generation,
                    "Concurrent alias kept stale {$mode} metadata.");
            }
            if ($mode === 'settings-race') {
                $settings = $indices->getSettings($index);
                verifyWrite($settings[$index]['settings']['index']['refresh_interval'] === '23s', 'Settings not applied.');
            } else {
                // 用适配器直接写入正例，避免管理器主动清理本进程 Mapping，掩盖跨进程失效遗漏。
                $client->index(['index' => $index, 'id' => '2', 'body' => ['name' => 'red blue'], 'refresh' => true]);
                foreach (['existing', 'fresh'] as $kind) {
                    $query = $kind === 'existing' ? $reader->newQuery() : new QueryBuilder($client, $target);
                    $query->where('name', 'like', 'red%');
                    verifyWrite(str_contains($query->toDslJson(), '"name.keyword"')
                        && $query->get()->pluck('_id')->all() === ['2'], "Stale {$mode} mapping for {$kind} reader.");
                }
            }
            echo "{$mode} metadata propagation OK\n";
        } finally {
            if ($worker?->isRunning()) {
                $worker->stop(1);
            }
            $indices->delete($index);
        }
    }
}
