<?php

namespace Lowell\EsQueryBuilder\Cache;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 一次查询对应一组固定的缓存键，重试期间也不切换到新的索引版本。
 * @internal
 */
final class QueryCacheManager
{
    public function __construct(
        private readonly string $pageKey,
        private readonly ?string $fullKey,
    ) {
    }

    public static function version(string $key): int
    {
        try {
            return (int) Cache::get($key, 0);
        } catch (Throwable) {
            return 0;
        }
    }

    public static function invalidate(string $index, string $key): void
    {
        try {
            $current = (int) Cache::get($key, 0);
            Cache::forever($key, $current + 1);
        } catch (Throwable $e) {
            Log::warning('Failed to bump index cache version', ['index' => $index, 'exception' => $e]);
        }
    }

    /** 首次读取和锁竞争重试使用相同的查找顺序。 */
    public function read(callable $slice): ?Collection
    {
        $page = Cache::get($this->pageKey);
        if ($page instanceof Collection) {
            return $page;
        }
        if ($this->fullKey !== null) {
            $full = Cache::get($this->fullKey);
            if ($full instanceof Collection) {
                return $slice($full);
            }
        }
        return null;
    }

    public function retry(callable $slice, int $attempts, int $delay): ?Collection
    {
        for ($attempt = 0; $attempt < $attempts; ++$attempt) {
            usleep($delay);
            $hit = $this->read($slice);
            if ($hit !== null) {
                return $hit;
            }
            $delay *= 2;
        }
        return null;
    }

    /** 未取得锁时由调用方决定重试和回源策略。 */
    public function withLock(int $ttl, callable $fetch): ?Collection
    {
        $lock = 'lock:' . $this->pageKey;
        if (!Cache::add($lock, 1, $ttl)) {
            return null;
        }
        try {
            return $fetch();
        } catch (Throwable $e) {
            Log::error('ES query failed while holding lock', ['exception' => $e, 'key' => $this->pageKey]);
            throw $e;
        } finally {
            Cache::forget($lock);
        }
    }

    public function put(Collection $result, int $ttl, bool $complete = false): void
    {
        $key = $complete && $this->fullKey !== null ? $this->fullKey : $this->pageKey;
        Cache::put($key, $result, $result->isEmpty() ? min(60, $ttl) : $ttl);
    }
}
