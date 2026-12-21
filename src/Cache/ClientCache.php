<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;
use WeakMap;

/** 给未启动 Laravel 的宿主注入 Illuminate 缓存。读取和写后失效必须使用同一仓库。 */
final class ClientCache
{
    /** @var WeakMap<object, Repository>|null */
    private static ?WeakMap $repositories = null;

    public static function register(object $client, Repository $repository): void
    {
        self::$repositories ??= new WeakMap();
        self::$repositories[$client] = $repository;
    }

    /** @internal 没有注入时使用宿主当前的默认仓库，不修改全局 Facade。 */
    public static function resolve(object $client): ?Repository
    {
        return self::$repositories[$client] ?? self::defaultRepository();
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
