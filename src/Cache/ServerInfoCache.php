<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use UnexpectedValueException;
use WeakMap;

/** @internal 每个客户端最多保留一个作用域的集群标识和版本，切换租户不会积累条目。 */
final class ServerInfoCache
{
    /** @var WeakMap<EsClientInterface, self>|null */
    private static ?WeakMap $clients = null;

    private ?array $info = null;

    private function __construct(
        private readonly string $scope,
        private readonly float $started,
        private readonly int $ttl,
    ) {
    }

    public static function ttl(EsClientInterface $client, mixed $value): int
    {
        if ($value === null || $value === '') {
            return ClientCacheScope::isFactoryClient($client) ? 30 : 0;
        }
        if ((!is_int($value) && !is_string($value))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new InvalidArgumentException('server_info_ttl must be a non-negative integer in seconds.');
        }
        return (int) $value;
    }

    public static function read(EsClientInterface $client, mixed $scope, int $ttl, bool $force): array
    {
        self::$clients ??= new WeakMap();
        if ($ttl === 0) {
            unset(self::$clients[$client]);
            return self::probe($client);
        }
        $key = ClientCacheScope::resolve($client, null, $scope);
        $now = hrtime(true) / 1e9;
        $entry = self::$clients[$client] ?? null;
        if (!$force && $entry?->info !== null && $entry->scope === $key
            && $now - $entry->started < min($ttl, $entry->ttl)) {
            return $entry->info;
        }

        // 先替换条目。刷新失败不得回退到旧版本，较早发出的慢请求也不能覆盖新探测。
        $entry = self::$clients[$client] = new self($key, $now, $ttl);
        $response = self::probe($client);
        // 等待时可能已有另一次探测完成。共享的 Capabilities 也要看到较新的结果。
        $latest = self::$clients[$client] ?? null;
        if ($latest !== $entry && $latest?->scope === $key && $latest->info !== null) {
            return $latest->info;
        }
        if (isset($response['cluster_uuid'])) {
            $entry->info = $response;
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
