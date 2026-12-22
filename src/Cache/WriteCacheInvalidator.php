<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Throwable;

/** @internal 写入可能触发动态映射。请求名和 ES 实际写入的物理索引都要失效。 */
final class WriteCacheInvalidator
{
    /** 保留名仅用于共享缓存版本，绝不发送给 ES。 */
    public const TOPOLOGY = '_all';

    /** @return list<string>|null 无法确认完整绑定时仍保留调用方已知的目标。 */
    private static function bindings(DocumentClientInterface|IndexClientInterface $client, string $target): ?array
    {
        if (!$client instanceof IndexClientInterface) {
            return null;
        }
        try {
            $targets = [];
            foreach ($client->getAlias(['index' => $target]) as $index => $info) {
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
        return ['targets' => self::bindings($client, $target), 'version' => $version];
    }

    private static function bindingVersion(object $client, string $target): ?int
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
        $after = self::bindings($client, $target);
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
        if (!ClientCache::hasCache($client)) {
            // 没有共享缓存也可能存在本地别名 Mapping。
            QueryBuilder::clearMappingCache();
            return;
        }
        $bindings = self::bindings($client, $targets[0]);
        if (!$confirmed || $bindings === null || !in_array($targets[0], $bindings, true)) {
            $targets[] = self::TOPOLOGY;
        }
        self::metadataChanged($client, ...$targets, ...($bindings ?? []));
    }

    /** 文档或批量写入响应不完整时，解析实际索引和别名。 */
    public static function invalidateResolved(
        DocumentClientInterface|IndexClientInterface $client,
        string $target,
        string ...$knownTargets,
    ): void {
        $targets = [$target, ...$knownTargets];
        if (ClientCache::hasCache($client)) {
            array_push($targets, ...(self::bindings($client, $target) ?? [self::TOPOLOGY]));
        }
        self::invalidateFor($client, ...$targets);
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
