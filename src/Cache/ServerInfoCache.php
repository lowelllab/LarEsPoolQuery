<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use UnexpectedValueException;
use WeakMap;

/** @internal 按客户端和授权作用域复用集群标识与版本。 */
final class ServerInfoCache
{
    /** @var WeakMap<EsClientInterface, MetadataCache>|null */
    private static ?WeakMap $clients = null;

    public static function stats(EsClientInterface $client): array
    {
        return (self::$clients[$client] ?? new MetadataCache())->stats();
    }

    public static function ttl(EsClientInterface $client, mixed $value): int
    {
        if ($value === null || $value === '') {
            return ClientCacheScope::isFactoryClient($client) ? 30 : 0;
        }
        return MetadataCache::nonNegativeInt($value, 'server_info_ttl');
    }

    public static function read(EsClientInterface $client, mixed $scope, int $ttl, bool $force, int $capacity = 32): array
    {
        self::$clients ??= new WeakMap();
        $key = ClientCacheScope::resolve($client, null, $scope);
        $cache = self::$clients[$client] ??= new MetadataCache();
        if ($force || !$ttl) {
            // 主动健康检查可能发生在整条连接切换集群之后，其余作用域也必须重新确认身份。
            $cache->invalidate();
        }
        $response = $cache->remember($key, $capacity, $ttl, static fn () => self::probe($client))['value'];
        if (!isset($response['cluster_uuid'])) {
            $cache->invalidate();
        }
        return $response;
    }

    /** 仅保留版本判断和作用域隔离需要的标量，不能通过响应对象把客户端保留在 WeakMap 中。 */
    private static function probe(EsClientInterface $client): array
    {
        $response = $client->info();
        $number = $response['version']['number'] ?? null;
        $flavor = $response['version']['build_flavor'] ?? 'default';
        $uuid = $response['cluster_uuid'] ?? null;
        if (!is_string($number) || !preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/D', $number)
            || !is_string($flavor) || ($uuid !== null && !is_string($uuid))) {
            throw new UnexpectedValueException('Invalid Elasticsearch server information.');
        }
        $info = ['version' => ['number' => $number, 'build_flavor' => $flavor]];
        if ($uuid !== null && trim($uuid) !== '' && $uuid !== '_na_') {
            $info['cluster_uuid'] = $uuid;
        } elseif (ClientCacheScope::isFactoryClient($client)) {
            throw new UnexpectedValueException('Missing Elasticsearch cluster identity.');
        }
        return $info;
    }
}
