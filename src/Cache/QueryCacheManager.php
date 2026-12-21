<?php

namespace Lowell\EsQueryBuilder\Cache;

use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RedisStore;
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
            if ($version === null && $store instanceof RedisStore) {
                self::seedRedisVersion($cache, $key);
                $version = $cache->get($key);
            }
            if ($version === null && !$store instanceof RedisStore) {
                return 0;
            }
            if (filter_var($version, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                throw new CacheUnavailable('Invalid index cache version.');
            }
            return (int) $version;
        } catch (Throwable $error) {
            // 无法读取版本时，不能以版本 0 查找历史结果。
            throw new CacheUnavailable('Cannot read index cache version.', 0, $error);
        }
    }

    /** Redis 可能单独淘汰版本键。用原子 add 初始化随机起点，避免重新命中历史版本。 */
    private static function seedRedisVersion(Repository $cache, string $key): void
    {
        $cache->add($key, random_int(1, PHP_INT_MAX >> 1), 365 * 86400);
    }

    public static function invalidate(string $index, string $key, ?Repository $cache = null): void
    {
        try {
            $cache ??= ClientCache::defaultRepository();
            $store = $cache?->getStore();
            if ($store instanceof RedisStore || $store instanceof ArrayStore) {
                if ($store instanceof RedisStore) {
                    self::seedRedisVersion($cache, $key);
                }
                if ($cache->increment($key) === false) {
                    throw new CacheUnavailable('Cache increment failed.');
                }
            } elseif ($store instanceof LockProvider) {
                // 文件驱动的 increment 是读后写，数据库驱动的 increment 要求键已存在。
                $store->lock('lock:' . $key, 10)->block(2, static function () use ($cache, $key) {
                    if (!$cache->forever($key, self::version($key, $cache) + 1)) {
                        throw new CacheUnavailable('Cache version update failed.');
                    }
                });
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
            $lock = $this->cache->getStore()->lock('lock:' . $this->pageKey, $lockTtl);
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
