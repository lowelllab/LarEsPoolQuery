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
    /** 按条件写入和刷新不会返回 _index，尽量解析实际索引，避免别名与物理索引缓存不一致。 */
    public static function invalidateResolved(
        DocumentClientInterface|IndexClientInterface $client,
        string $target,
        string ...$knownTargets,
    ): void {
        $targets = [$target, ...$knownTargets];
        if ($client instanceof IndexClientInterface && ClientCache::resolve($client) !== null) {
            try {
                $metadata = $client->getAlias(['index' => $target]);
                foreach ($metadata as $index => $info) {
                    $targets[] = (string) $index;
                    // 使用 skip_bootstrap 的读请求没有物理索引信息，也要让别名缓存失效。
                    foreach (($info['aliases'] ?? []) as $alias => $_) {
                        $targets[] = (string) $alias;
                    }
                }
            } catch (Throwable) {
                // 仅有写入权限时仍要清理请求名，元数据读取失败不能掩盖原始写入结果。
            }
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
        $cache = ClientCache::resolve($client);
        foreach (array_unique($targets) as $target) {
            QueryBuilder::clearMappingCache($target);
            if ($cache !== null) {
                if ($metadata) {
                    QueryCacheManager::invalidate($target, QueryCacheManager::mappingKey($target), $cache, $client);
                }
                QueryBuilder::clearIndexCacheIn($target, $cache, $client);
            }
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
