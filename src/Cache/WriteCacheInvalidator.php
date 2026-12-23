<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use Throwable;

/** @internal 写入可能触发动态映射。请求名和 ES 实际写入的物理索引都要失效。 */
final class WriteCacheInvalidator
{
    /** 保留名仅用于共享缓存版本，绝不发送给 ES。 */
    public const TOPOLOGY = '_all';

    /**
     * @param string[] $names
     * @return list<string>|null 无法确认完整绑定时仍保留调用方已知的目标。
     */
    private static function bindings(
        DocumentClientInterface|IndexClientInterface $client,
        array $names,
        bool $physical = false,
    ): ?array {
        if (!$client instanceof IndexClientInterface || !$names) {
            return null;
        }
        try {
            foreach ($names as $name) {
                WriteGuard::target($name);
            }
            $targets = [];
            $response = $client->getAlias(['index' => implode(',', $names)]);
            // 别名恰好同名也不能证明物理索引仍存在。批量请求必须覆盖全部物理目标。
            if ($physical && (count($response) !== count($names) || array_diff($names, array_keys($response)))) {
                return null;
            }
            foreach ($response as $index => $info) {
                if ((string) $index === '' || !is_array($info['aliases'] ?? null)) {
                    return null;
                }
                $targets[] = (string) $index;
                foreach ($info['aliases'] as $alias => $options) {
                    if ((string) $alias === '' || !is_array($options)) {
                        return null;
                    }
                    $targets[] = (string) $alias;
                }
            }
            return $targets ?: null;
        } catch (Throwable) {
            // 允许仅有写入权限的账号，不能以元数据错误覆盖写入结果。
            return null;
        }
    }

    /** @return array{targets:?array,version:?int}|null 先读取版本，防止读取元数据期间多次切换又回到原绑定。 */
    public static function snapshot(DocumentClientInterface|IndexClientInterface $client, string $target): ?array
    {
        if (!ClientCache::hasCache($client)) {
            return null;
        }
        $version = self::bindingVersion($client, $target);
        return ['targets' => self::bindings($client, [$target]), 'version' => $version];
    }

    public static function bindingVersion(object $client, string $target): ?int
    {
        try {
            $cache = ClientCache::resolve($client);
            return $cache === null ? null : QueryCacheManager::version(QueryCacheManager::mappingKey($target), $cache);
        } catch (Throwable) {
            return null;
        }
    }

    /** 按条件写入和刷新只提交一次。失败、超时也可能已更新了部分文档。 */
    public static function invalidateSnapshot(
        DocumentClientInterface|IndexClientInterface $client,
        string $target,
        ?array $before,
    ): void {
        if ($before === null && !ClientCache::hasCache($client)) {
            self::invalidateFor($client, $target);
            return;
        }
        $after = self::bindings($client, [$target]);
        $targets = [$target, ...($before['targets'] ?? []), ...($after ?? [])];
        // 两个端点无法列出中间绑定。只在版本变化、元数据不可读时扩大失效范围。
        if (!isset($before['targets'], $before['version']) || $after === null
            || $before['version'] !== self::bindingVersion($client, $target)) {
            $targets[] = self::TOPOLOGY;
        }
        self::invalidateFor($client, ...$targets);
    }

    /** 模板可能添加请求中没有声明的别名。响应丢失时也尝试读取实际绑定。 */
    public static function indexCreated(IndexClientInterface $client, array $targets, bool $confirmed): void
    {
        self::createdTargets($client, $targets, [$targets[0]], $confirmed);
    }

    /**
     * 新文档可能触发自动建索引，未确认的 Bulk 项也可能已写入。每批一次解析实际索引，
     * 包含管道改写的目标和模板添加的别名。无法确认物理目标时同步轮换共享版本。
     * @param list<string> $targets
     * @param list<string> $physical
     */
    public static function createdTargets(
        DocumentClientInterface|IndexClientInterface $client,
        array $targets,
        array $physical,
        bool $confirmed = true,
    ): void {
        if (!ClientCache::hasCache($client)) {
            // 没有共享缓存也可能存在本地别名 Mapping。
            QueryBuilder::clearMappingCache();
            return;
        }
        $physical = array_unique($physical);
        $bindings = self::bindings($client, $physical, $confirmed);
        if (!$confirmed || $bindings === null) {
            $targets[] = self::TOPOLOGY;
            if ($client instanceof EsClientInterface) {
                Telemetry::forClient($client)->signal('cache.invalidate', 'fallback', [
                    'reason' => $confirmed ? 'unresolved_bindings' : 'unconfirmed_write',
                ]);
            }
        }
        self::clearTargets($client, true, [...$targets, ...$physical, ...($bindings ?? [])]);
    }

    /** 文档或批量写入响应不完整时，解析实际索引和别名。 */
    public static function invalidateResolved(
        DocumentClientInterface|IndexClientInterface $client,
        string $target,
        string ...$knownTargets,
    ): void {
        // 请求名可以是别名，失败时也可能已经应用了模板，或只返回了部分实际目标。
        self::createdTargets($client, [$target, ...$knownTargets], [$target], false);
    }

    /** 响应丢失时服务端可能已经写入。明确的版本冲突未写入，不增加额外请求。 */
    public static function submit(DocumentClientInterface $client, string $index, callable $write, string ...$knownTargets): array
    {
        try {
            return $write();
        } catch (Throwable $e) {
            if ($e->getCode() !== 409) {
                self::invalidateResolved($client, $index, ...$knownTargets);
            }
            throw $e;
        }
    }

    public static function invalidateFor(DocumentClientInterface|IndexClientInterface $client, string ...$targets): void
    {
        self::clearTargets($client, false, $targets);
    }

    /** 索引、映射及别名管理改变查询依赖。单独轮换元数据版本，避免文档写入引发跨进程映射重载。 */
    public static function metadataChanged(IndexClientInterface $client, string ...$targets): void
    {
        self::clearTargets($client, true, $targets);
    }

    private static function clearTargets(DocumentClientInterface|IndexClientInterface $client, bool $metadata, array $targets): void
    {
        $targets = array_unique($targets);
        if (in_array(self::TOPOLOGY, $targets, true)) {
            QueryBuilder::clearMappingCache();
        } else {
            foreach ($targets as $target) {
                QueryBuilder::clearMappingCache($target);
            }
        }
        $cache = ClientCache::forInvalidation($client, $targets, $metadata);
        if ($cache === null) {
            return;
        }
        foreach ($targets as $target) {
            if ($metadata && $target !== self::TOPOLOGY) {
                QueryCacheManager::invalidate($target, QueryCacheManager::mappingKey($target), $cache, $client);
            }
            QueryBuilder::clearIndexCacheIn($target, $cache, $client);
        }
    }

    public static function invalidate(string ...$targets): void
    {
        foreach (array_unique($targets) as $target) {
            QueryBuilder::clearMappingCache($target);
            QueryBuilder::clearIndexCache($target);
        }
    }
}
