<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use WeakMap;

/** @internal 工厂客户端按连接配置共享缓存，未知来源的客户端只允许同一实例复用。 */
final class ClientCacheScope
{
    /** @var WeakMap<EsClientInterface, array{identity:string, factory:bool}>|null */
    private static ?WeakMap $identities = null;

    /** 仅保存连接指纹，不能将主机中的凭据或认证信息直接拼入缓存键。 */
    public static function register(EsClientInterface $client, array $hosts, ?string $username, ?string $password): void
    {
        self::$identities ??= new WeakMap();
        self::$identities[$client] = [
            'identity' => hash('sha256', serialize([$hosts, $username, $password])),
            'factory' => true,
        ];
    }

    public static function isFactoryClient(EsClientInterface $client): bool
    {
        return self::$identities[$client]['factory'] ?? false;
    }

    public static function resolve(EsClientInterface $client, ?string $clusterUuid, mixed $scope): string
    {
        if (!is_string($scope) && !is_int($scope)) {
            throw new InvalidArgumentException('cache_scope must be a string or integer.');
        }
        self::$identities ??= new WeakMap();
        // spl_object_id 在对象释放后可能复用，不能用作跨请求的命名空间。
        $entry = self::$identities[$client] ??= ['identity' => bin2hex(random_bytes(16)), 'factory' => false];
        return hash('sha256', serialize([$entry['identity'], $clusterUuid, $scope]));
    }
}
