<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Repository;
use Illuminate\Events\Dispatcher;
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

/** 由 check-write-consistency.php 启动。读进程始终保留原构建器，同时检查新建构建器。 */
function readDuringDependencySwitch(
    EsClientInterface $client, Repository $cache, string $prefix, string $dir, string $mode,
): void {
    $hits = $fetches = 0;
    Telemetry::register($client, ['observer' => static function (array $event) use (&$hits, &$fetches): void {
        if (in_array($event['operation'], ['search', 'count'], true)) {
            ++$fetches;
        }
        if ($event['outcome'] === 'hit' && in_array($event['operation'], ['cache.get', 'cache.paginate'], true)) {
            ++$hits;
        }
    }]);
    $reader = static fn () => (new QueryBuilder($client, "{$prefix}_shared"))->withCache()->orderBy('rank');
    $query = $reader();
    verifyWrite($query->get()->pluck('rank')->all() === [1, 2, 3] && $hits === 1, 'Shared result was not warm.');

    // 首次分页读取未命中后暂停。父进程先完成回填并释放锁，再让本进程取锁复查。
    $events = new Dispatcher();
    $released = false;
    $events->listen(CacheMissed::class, static function (CacheMissed $event) use ($dir, $mode, &$released): void {
        if (!$released && str_starts_with($event->key, 'es_query_')) {
            $released = touch("{$dir}/{$mode}-miss") && waitForMetadataMarker("{$dir}/{$mode}-fill");
        }
    });
    $cache->setEventDispatcher($events);
    $page = $query->paginate(10, 1);
    verifyWrite($released && $hits === 2 && $fetches === 0 && $page->total() === 3
        && array_column($page->items(), 'rank') === [1, 2, 3], "{$mode} missed the lock recheck.");

    foreach ([
        'evict' => [1, 20, 30],
        'update' => [1, 20, 31],
        'switch' => [1, 4],
        'follow' => [1, 40],
    ] as $phase => $expected) {
        verifyWrite(touch("{$dir}/{$mode}-{$phase}") && waitForMetadataMarker("{$dir}/release-{$phase}"),
            "{$mode} timed out before {$phase}.");
        foreach (['existing', 'fresh'] as $kind) {
            // 先执行旧实例，避免新实例提前刷新同一进程的 Mapping。
            $current = $kind === 'existing' ? $query : $reader();
            $ranks = $current->get()->pluck('rank')->all();
            $page = $current->paginate(10, 1);
            verifyWrite($ranks === $expected && $page->total() === count($expected)
                && array_column($page->items(), 'rank') === $expected, "Stale {$mode} {$kind} read after {$phase}.");
        }
    }
}

/**
 * @param callable(string): Process $start
 * @param callable(Process): void $join
 */
function checkDependencySwitch(
    EsClientInterface&IndexClientInterface&DocumentClientInterface $client,
    Repository $cache,
    string $prefix,
    string $dir,
    callable $start,
    callable $join,
): void {
    $indices = new IndexManager($client);
    $docs = new DocumentManager($client, defaultRefresh: true);
    $alias = "{$prefix}_shared";
    $physical = $created = $workers = [];
    $await = static function (string $phase) use (&$workers, $dir): void {
        foreach ($workers as $mode => $worker) {
            verifyWrite(waitForMetadataMarker("{$dir}/{$mode}-{$phase}", $worker),
                "Missing {$mode} barrier for {$phase}. " . $worker->getErrorOutput());
        }
    };
    try {
        foreach ([1, 2, 3, 4] as $id) {
            $name = $physical[$id] = "{$prefix}_source_{$id}";
            $indices->create($name, [
                'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
                'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
            ] + ($id < 4 ? ['aliases' => [$alias => new stdClass()]] : []));
            $created[] = $name;
            $docs->index($name, $id, ['rank' => $id]);
        }
        $query = (new QueryBuilder($client, $alias))->withCache()->orderBy('rank');
        verifyWrite($query->get()->pluck('rank')->all() === [1, 2, 3], 'Unexpected alias warmup.');
        $aliasKey = QueryCacheManager::indexKey($alias);
        $aliasVersion = $cache->get($aliasKey);
        foreach (['dependency-1', 'dependency-2', 'dependency-3'] as $mode) {
            $workers[$mode] = $start($mode);
        }
        $await('miss');
        verifyWrite($query->paginate(10, 1)->total() === 3, 'Missing parent page.');
        foreach ($workers as $mode => $worker) {
            // 逐个放行，确保每个都能取得已释放的锁，不能靠竞争时的等待重试命中。
            verifyWrite(touch("{$dir}/{$mode}-fill") && waitForMetadataMarker("{$dir}/{$mode}-evict", $worker),
                "Missing {$mode} recheck. " . $worker->getErrorOutput());
        }

        // 绕开管理器，只逐出两个物理来源的结果版本。别名版本和旧结果仍在，不能复用旧结果。
        $evicted = [];
        foreach ([2, 3] as $id) {
            $key = QueryCacheManager::indexKey($physical[$id]);
            $evicted[$key] = (int) $cache->get($key);
            $client->index(['index' => $physical[$id], 'id' => (string) $id,
                'body' => ['rank' => $id * 10], 'refresh' => true]);
            verifyWrite($evicted[$key] > 0 && $cache->forget($key), 'Could not evict source version.');
        }
        verifyWrite(touch("{$dir}/release-evict"), 'Could not start concurrent cold reads.');
        $await('update');
        foreach ($evicted as $key => $before) {
            $after = (int) $cache->get($key);
            verifyWrite($after > 0 && $after !== $before, 'Evicted source version was not renewed.');
        }
        $docs->update($physical[3], 3, ['rank' => 31]);
        verifyWrite((int) $aliasVersion > 0 && $cache->get($aliasKey) === $aliasVersion,
            'Alias invalidation masked a physical dependency.');
        verifyWrite(touch("{$dir}/release-update"), 'Could not release physical update readers.');
        $await('switch');
        (new AliasManager($client))->update([
            ['remove' => ['index' => $physical[2], 'alias' => $alias]],
            ['remove' => ['index' => $physical[3], 'alias' => $alias]],
            ['add' => ['index' => $physical[4], 'alias' => $alias]],
        ]);
        verifyWrite(touch("{$dir}/release-switch"), 'Could not release alias switch readers.');
        $await('follow');
        $aliasVersion = $cache->get($aliasKey);
        $docs->update($physical[4], 4, ['rank' => 40]);
        verifyWrite((int) $aliasVersion > 0 && $cache->get($aliasKey) === $aliasVersion,
            'Alias invalidation masked the new source dependency.');
        verifyWrite(touch("{$dir}/release-follow"), 'Could not release final readers.');
        foreach ($workers as $worker) {
            $join($worker);
        }
        verifyWrite($query->withCache(false)->get()->pluck('rank')->all() === [1, 40], 'Unexpected final ES state.');
        echo "3 readers, lock recheck, 2 source evictions, physical writes and shared alias switch OK\n";
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
        foreach ($created as $name) {
            $indices->delete($name);
        }
    }
}
