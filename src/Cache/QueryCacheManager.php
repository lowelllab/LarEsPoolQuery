<?php

namespace Lowell\EsQueryBuilder\Cache;

use Closure;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Cache\TaggedCache;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/** @internal 按请求快照读写同一版本的键，失效时在途查询只能回填旧版本。 */
final class QueryCacheManager
{
    private readonly Repository $cache;

    /** @param null|Closure(bool, string, array=): void $signal */
    public function __construct(
        private readonly string $pageKey,
        private readonly ?string $fullKey = null,
        private readonly ?Closure $signal = null,
        ?Repository $cache = null,
    ) {
        $this->cache = $cache ?? ClientCache::defaultRepository() ?? throw new CacheUnavailable('No cache repository.');
    }

    public static function version(string $key, ?Repository $cache = null): int
    {
        try {
            $cache ??= ClientCache::defaultRepository() ?? throw new CacheUnavailable('No cache repository.');
            $store = $cache->getStore();
            if (!$store instanceof LockProvider) {
                throw new CacheUnavailable('Cache store does not support locks.');
            }
            $version = $cache->get($key);
            return $version === null
                ? self::updateVersion($cache, $store, $key, false)
                : self::parseVersion($version);
        } catch (Throwable $error) {
            // 无法读取版本时，不能以版本 0 查找历史结果。
            throw new CacheUnavailable('Cannot read index cache version.', 0, $error);
        }
    }

    private static function parseVersion(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new CacheUnavailable('Invalid index cache version.');
        }
        return (int) $value;
    }

    /** 单独淘汰版本键后，首次读和首次写都必须使用新的随机起点。 */
    private static function updateVersion(Repository $cache, LockProvider $store, string $key, bool $increment): int
    {
        if ($store instanceof RedisStore && ($cache::class === CacheRepository::class || $cache instanceof TaggedCache)) {
            // 单条脚本封闭 add 和 increment 之间的淘汰窗口。返回十进制字符串，避免 Lua 浮点数截断。
            // 旧版 phpredis 可能存有序列化的整数。不能递增时重新生成代次，不能沿用旧值。
            $script = <<<'LUA'
                local current = redis.call('get', KEYS[1])
                if current and ARGV[2] == '0' then
                    return current
                end
                if current and type(redis.pcall('incr', KEYS[1])) == 'number' then
                    return redis.call('get', KEYS[1])
                end
                redis.call('setex', KEYS[1], 31536000, ARGV[1])
                return ARGV[1]
                LUA;
            $item = $cache instanceof TaggedCache ? $cache->taggedItemKey($key) : $key;
            return self::parseVersion($store->connection()->eval(
                $script, 1, $store->getPrefix() . $item, (string) random_int(1, PHP_INT_MAX >> 1), $increment ? '1' : '0',
            ));
        }

        // 并非所有仓库的 add 或 increment 都是原子操作。初始化和写后失效共用锁，锁内重新读取。
        $lock = $store->lock('lock:' . $key, 10);
        $deadline = hrtime(true) + 2_000_000_000;
        while (!$lock->get()) {
            // 普通读取抢不到初始化锁直接回源。写入保持最多 2 秒等待，兼容没有 now() 的独立宿主。
            if (!$increment || hrtime(true) >= $deadline) {
                throw new CacheUnavailable('Cannot acquire cache version lock.');
            }
            usleep(20_000);
        }
        try {
            $value = $cache->get($key);
            if ($value !== null && !$increment) {
                return self::parseVersion($value);
            }
            $version = $value === null ? random_int(1, PHP_INT_MAX >> 1) : self::parseVersion($value) + 1;
            if (!is_int($version)
                || (method_exists($lock, 'isOwnedByCurrentProcess') && !$lock->isOwnedByCurrentProcess())
                || !$cache->forever($key, $version)) {
                throw new CacheUnavailable('Cache version update failed.');
            }
            return $version;
        } finally {
            $lock->release();
        }
    }

    public static function invalidate(string $index, string $key, ?Repository $cache = null): void
    {
        try {
            $cache ??= ClientCache::defaultRepository();
            $store = $cache?->getStore();
            if ($store instanceof LockProvider) {
                self::updateVersion($cache, $store, $key, true);
            }
        } catch (Throwable) {
            // ES 写入可能已成功，缓存或日志故障不能诱发写入重放。
            try {
                Log::warning('Failed to bump index cache version');
            } catch (Throwable) {
                // 独立的静态失效入口可能没有可用的日志服务。
            }
        }
    }

    /** null 切片回调表示 paginate 缓存，数据为 [Collection, int]。 */
    private function read(?callable $slice): Collection|array|null
    {
        try {
            $page = $this->cache->get($this->pageKey);
            if ($slice === null) {
                return is_array($page) && ($page[0] ?? null) instanceof Collection && is_int($page[1] ?? null)
                    ? [clone $page[0], $page[1]] : null;
            }
            if ($page instanceof Collection) {
                return clone $page;
            }
            $full = $this->fullKey === null ? null : $this->cache->get($this->fullKey);
        } catch (Throwable $error) {
            throw new CacheUnavailable('Cannot read query cache.', 0, $error);
        }
        return $full instanceof Collection ? $slice(clone $full) : null;
    }

    public function retry(?callable $slice, int $attempts, int $delay): Collection|array|null
    {
        $delay = max(0, min(1000000, $delay));
        $started = hrtime(true);
        $waits = 0;
        $hit = null;
        try {
            while ($waits < $attempts && $hit === null) {
                ++$waits;
                usleep($delay);
                $hit = $this->read($slice);
                $delay = min(1000000, $delay * 2);
            }
        } finally {
            $this->signal?->__invoke($slice === null, 'wait', [
                'wait_ms' => (hrtime(true) - $started) / 1e6,
                'wait_attempts' => $waits,
            ]);
        }
        $this->signal?->__invoke($slice === null, $hit === null ? 'fallback' : 'hit');
        return $hit;
    }

    /** $load 返回 [结果, 是否为完整集合]。仅缓存 I/O 故障可降级，禁止重放失败的搜索。 */
    public function remember(int $ttl, int $lockTtl, callable $load, callable $wait, ?callable $slice = null): Collection|array
    {
        $hit = $this->read($slice);
        if ($hit !== null) {
            $this->signal?->__invoke($slice === null, 'hit');
            return $hit;
        }

        try {
            $store = $this->cache->getStore();
            if (!$store instanceof LockProvider) {
                throw new CacheUnavailable('Cache store does not support locks.');
            }
            $lock = $store->lock('lock:' . $this->pageKey, $lockTtl);
            $started = hrtime(true);
            $acquired = $lock->get();
        } catch (Throwable $error) {
            throw new CacheUnavailable('Cannot acquire query cache lock.', 0, $error);
        }
        if (!$acquired) {
            return $wait();
        }
        $outcome = null;
        $cacheError = false;
        try {
            // 首次未命中到获得锁之间，前一持有者可能已写完并释放锁。
            $hit = $this->read($slice);
            if ($hit !== null) {
                $outcome = 'hit';
                return $hit;
            }
            $outcome = 'miss';
            [$result, $complete] = $load();
            $key = $complete && $this->fullKey !== null ? $this->fullKey : $this->pageKey;
            $items = $result instanceof Collection ? $result : $result[0];
            try {
                // 超时的旧持有者不能覆盖新结果。add 也保护与其他窗口共享的 full key。
                if ($ttl > 0 && hrtime(true) - $started < $lockTtl * 1000000000
                    && (!method_exists($lock, 'isOwnedByCurrentProcess') || $lock->isOwnedByCurrentProcess())) {
                    // ArrayStore 默认按引用保留对象，调用方修改返回集合不能改变缓存。
                    $payload = $result instanceof Collection ? clone $result : [clone $items, $result[1]];
                    $this->cache->add($key, $payload, $items->isEmpty() ? min(60, $ttl) : $ttl);
                }
            } catch (Throwable) {
                $cacheError = true;
            }
            return $result;
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                $cacheError = true;
            }
            // 先释放锁再通知观察器，避免日志和指标回调延长临界区。
            if ($outcome !== null) {
                $this->signal?->__invoke($slice === null, $outcome);
            }
            if ($cacheError) {
                $this->signal?->__invoke($slice === null, 'error');
            }
        }
    }
}
