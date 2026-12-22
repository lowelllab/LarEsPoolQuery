<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use stdClass;
use Throwable;
use WeakMap;

/** 给未启动 Laravel 的宿主注入 Illuminate 缓存。读取和写后失效必须使用同一仓库。 */
final class ClientCache
{
    /** @var WeakMap<object, Repository>|null */
    private static ?WeakMap $repositories = null;
    /** @var WeakMap<object, callable(string): void>|null */
    private static ?WeakMap $failureHandlers = null;
    /** @var WeakMap<object, stdClass>|null 仓库尚未解析成功时只能按客户端记录待失效目标。 */
    private static ?WeakMap $unresolved = null;

    /**
     * 仓库解析失败或版本更新和删除均失败时通知宿主持久化补偿任务。
     * @param callable(string): void $handler
     */
    public static function onInvalidationFailure(object $client, callable $handler): void
    {
        self::$failureHandlers ??= new WeakMap();
        self::$failureHandlers[$client] = $handler;
    }

    /** @internal 业务回调与日志、观测器分离，后两者不能包含索引名。 */
    public static function reportFailure(object $client, string $index): void
    {
        try {
            $handler = self::$failureHandlers[$client] ?? null;
            if ($handler !== null) {
                $handler($index);
            }
        } catch (Throwable) {
            // 回调失败不改变 ES 已确认的写入结果。
        }
    }

    /** @internal 同一套脱敏事件覆盖仓库解析、映射版本和结果版本故障。 */
    public static function reportInvalidation(string $index, string $kind, bool $pending, ?object $client): void
    {
        if ($client instanceof EsClientInterface) {
            $monitor = Telemetry::forClient($client);
            $monitor->signal('cache.invalidate', 'error', ['error_type' => $kind]);
            $monitor->signal('cache.invalidate', $pending ? 'pending' : 'recovered');
        }
        try {
            Log::warning('Failed to bump index cache version', ['pending' => $pending, 'error_type' => $kind]);
        } catch (Throwable) {
            // 独立宿主可能没有可用的日志服务。
        }
        if ($pending && $client !== null) {
            self::reportFailure($client, $index);
        }
    }

    public static function register(object $client, Repository $repository): void
    {
        self::$repositories ??= new WeakMap();
        self::$repositories[$client] = $repository;
    }

    /** @internal 仅判断是否配置缓存。不可用时仍需收集写入涉及的索引和别名。 */
    public static function hasCache(object $client): bool
    {
        try {
            return isset(self::$repositories[$client]) || Cache::getFacadeApplication()?->bound('cache');
        } catch (Throwable) {
            return true;
        }
    }

    /** @internal 未配置缓存的独立宿主无需补偿。先记录全部目标，再允许回调重入。 */
    public static function forInvalidation(object $client, array $targets, bool $metadata): ?Repository
    {
        $cache = self::$repositories[$client] ?? self::defaultRepository();
        if ($cache !== null || !self::hasCache($client)) {
            return $cache;
        }

        self::$unresolved ??= new WeakMap();
        $state = self::$unresolved[$client] ??= (object) ['targets' => [], 'repairing' => false];
        $targets = array_unique($targets);
        foreach ($targets as $target) {
            // 后续文档写入不能覆盖先前的映射变更。每次用新的标记隔离正在进行的补偿。
            $state->targets[$target] = (object) [
                'metadata' => $target !== WriteCacheInvalidator::TOPOLOGY
                    && ($metadata || ($state->targets[$target]->metadata ?? false)),
            ];
        }
        foreach ($targets as $target) {
            self::reportInvalidation((string) $target, 'repository', true, $client);
        }
        return null;
    }

    /** @internal 重新取得仓库后先轮换未确认的版本。补偿期间并发读取直接回源 ES。 */
    public static function resolve(object $client): ?Repository
    {
        $state = self::$unresolved[$client] ?? null;
        if ($state === null) {
            return self::$repositories[$client] ?? self::defaultRepository();
        }
        if ($state->repairing) {
            return null;
        }
        $state->repairing = true;
        try {
            $cache = self::$repositories[$client] ?? self::defaultRepository();
            if ($cache === null) {
                return null;
            }
            foreach ($state->targets as $target => $ticket) {
                $index = (string) $target;
                $mapping = !$ticket->metadata || QueryCacheManager::invalidate(
                    $index, QueryCacheManager::mappingKey($index), $cache, wait: false,
                );
                $result = QueryCacheManager::invalidate($index, QueryCacheManager::indexKey($index), $cache, wait: false);
                if ($mapping && $result && $state->targets[$target] === $ticket) {
                    unset($state->targets[$target]);
                }
            }
            if ($state->targets) {
                return null;
            }
            unset(self::$unresolved[$client]);
            return $cache;
        } finally {
            $state->repairing = false;
        }
    }

    /** @internal 旧的按索引名失效 API 没有客户端参数，须覆盖进程内仍在使用的所有仓库。 */
    public static function all(): array
    {
        $repositories = [];
        if (($default = self::defaultRepository()) !== null) {
            $repositories[spl_object_id($default)] = $default;
        }
        foreach (self::$repositories ?? [] as $repository) {
            $repositories[spl_object_id($repository)] = $repository;
        }
        return array_values($repositories);
    }

    /** @internal */
    public static function defaultRepository(): ?Repository
    {
        try {
            if (!Cache::getFacadeApplication()?->bound('cache')) {
                return null;
            }
            $cache = Cache::getFacadeRoot();
            return $cache instanceof Repository ? $cache : $cache?->store();
        } catch (Throwable) {
            return null;
        }
    }
}
