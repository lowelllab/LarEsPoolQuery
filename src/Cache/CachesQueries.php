<?php

namespace Lowell\EsQueryBuilder\Cache;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** @internal 将当前构建器的查询状态转换为缓存键和缓存策略。 */
trait CachesQueries
{
    protected $useCache = false;
    protected $cacheTTL = 300;
    protected $version = '1.0';
    protected $cacheStrategy = 'default';
    protected $cacheFullResult = false;

    /** 保留原有的受保护属性，供子类指定索引版本。 */
    protected $indexCacheVersion = null;

    /** 本次调用的请求和版本快照，供原有受保护的缓存键、重试钩子使用。 */
    private ?array $cacheSnapshot = null;

    /**
     * 设置是否使用缓存
     */
    public function withCache(bool $useCache = true)
    {
        $this->useCache = $useCache;
        return $this;
    }

    /**
     * 设置缓存策略
     */
    public function cacheStrategy(string $strategy)
    {
        $this->cacheStrategy = $strategy;
        return $this;
    }

    /**
     * 设置是否缓存完整结果集
     */
    public function cacheFullResult(bool $cacheFull = true)
    {
        $this->cacheFullResult = $cacheFull;
        return $this;
    }

    /**
     * 设置缓存过期时间
     */
    public function cacheTTL(int $seconds)
    {
        $this->cacheTTL = $seconds;
        return $this;
    }

    /**
     * 设置数据版本号，用于控制缓存失效
     */
    public function setVersion(string $version)
    {
        $this->version = $version;
        return $this;
    }

    /** 仅缓存数据，分页 URL 和查询字符串必须取自当前请求。 */
    private function pageData(int $page, int $perPage, callable $fetch): array
    {
        $requests = $this->pageRequests($page, $perPage);
        $load = fn () => $fetch($requests['search'], $requests['count']);
        if (!$this->useCache || (!$this->cacheFullResult && $perPage > $this->config['cache_full_result_threshold'])) {
            return $load();
        }

        $key = $this->withCacheSnapshot($requests, fn () => $this->getPaginateCacheKey($page, $perPage));
        return Cache::remember($key, $this->cacheTTL, $load);
    }

    private function getCachedResults(): Collection
    {
        $params = $this->buildParams();
        return $this->withCacheSnapshot(['search' => $params], fn () => $this->readCachedResults($params));
    }

    private function withCacheSnapshot(array $requests, callable $callback): mixed
    {
        $previous = $this->cacheSnapshot;
        $this->cacheSnapshot = $this->cacheKeyData($requests);
        try {
            return $callback();
        } finally {
            $this->cacheSnapshot = $previous;
        }
    }

    private function readCachedResults(array $params): Collection
    {
        $cacheKey = $this->generateCacheKey();
        // 游标或子类改写的分页窗口无法用构建器的 offset / limit 在本地切片。
        $fullKey = $this->canSliceFullResult($params) ? $this->generateFullResultCacheKey() : null;
        $cache = new QueryCacheManager($cacheKey, $fullKey);
        $hit = $cache->read($this->applyPaginationToCachedResult(...));
        if ($hit !== null) {
            if ($this->config['log_queries']) {
                $this->dslLogger()->debug('ES cache hit', ['key' => $cacheKey, 'index' => $this->index]);
            }
            return $hit;
        }

        $result = $cache->withLock($this->determineLockTTL(), function () use ($cache, $cacheKey, $params) {
            $response = $this->client->search($params);
            $result = $this->processResults($response);
            $complete = $this->shouldCacheFullResult() && $this->responseIsCompleteResult($response, $result);
            $ttl = $this->determineCacheTTL();
            $cache->put($result, $ttl, $complete);
            if ($this->config['log_queries']) {
                $this->dslLogger()->debug('ES cache updated', ['key' => $cacheKey, 'ttl' => $ttl]);
            }
            return $result;
        });

        return $result ?? $this->retryGetCache($cacheKey, $fullKey);
    }

    protected function retryGetCache(string $cacheKey, ?string $fullKey = null)
    {
        $cache = new QueryCacheManager($cacheKey, $fullKey);
        $hit = $cache->retry(
            $this->applyPaginationToCachedResult(...),
            $this->config['cache_retry_max'] ?? 3,
            $this->config['cache_retry_delay'] ?? 200000,
        );
        if ($hit !== null) {
            return $hit;
        }

        Log::warning('ES cache retry exhausted, falling back to ES', ['key' => $cacheKey]);
        $params = $this->cacheSnapshot['search'] ?? $this->buildParams();
        $result = $this->processResults($this->client->search($params));
        $cache->put($result, min($this->determineCacheTTL(), 60));
        return $result;
    }

    protected function responseIsCompleteResult(array $response, Collection $result): bool
    {
        if ($this->offset > 0 || !empty($this->searchAfter)) {
            return false;
        }

        $total = $response['hits']['total'] ?? null;
        if (is_array($total)) {
            // relation=gte 仅表示下界，无法证明结果完整。
            if (($total['relation'] ?? 'eq') !== 'eq') {
                return false;
            }
            $total = $total['value'] ?? null;
        }
        return $total !== null && $result->count() >= (int) $total;
    }

    private function canSliceFullResult(array $params): bool
    {
        if (!empty($this->searchAfter) || isset($params['body']['search_after'])
            || isset($params['body']['from']) || isset($params['body']['size'])) {
            return false;
        }
        if ($this->limit <= 0) {
            return $this->offset === 0 && !isset($params['size']) && !isset($params['from']);
        }
        return ($params['from'] ?? null) === $this->offset && ($params['size'] ?? null) === $this->limit;
    }

    private function cacheScopeKey(): string
    {
        return ClientCacheScope::resolve(
            $this->client,
            $this->serverInfo['cluster_uuid'] ?? null,
            $this->config['cache_scope'] ?? '',
        );
    }

    /** 缓存身份取决于子类处理后的请求，含 routing、动态过滤及分页计数请求。 */
    private function cacheKeyData(array $requests): array
    {
        $data = [
            'scope' => $this->cacheScopeKey(),
            'index' => $this->index,
            'index_cache_version' => $this->indexCacheVersion(),
            'version' => $this->version,
            'aliases' => $this->fieldAliases,
        ] + $requests;
        // 切换别名后复用原查询对象，也要根据当前的物理索引计算缓存键。
        if ($this->mappingSources && empty($this->config['skip_bootstrap'])) {
            $this->bootstrapFieldMapping();
        }
        $sources = $this->mappingSources;
        foreach ($requests as $params) {
            // 子类也可能根据租户改写实际索引，写后失效必须覆盖该目标。
            foreach ((array) ($params['index'] ?? []) as $target) {
                if (is_string($target) && $target !== $this->index) {
                    $sources[] = $target;
                }
            }
        }
        foreach (array_unique($sources) as $index) {
            $data['source_versions'][$index] = QueryCacheManager::version(self::indexCacheVersionKey($index));
        }
        return $data;
    }

    private function queryCacheKey(array $data, string $prefix = ''): string
    {
        $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        return $this->config['cache_prefix'] . $prefix . hash('sha256', $encoded);
    }

    protected function generateCacheKey()
    {
        return $this->queryCacheKey($this->cacheSnapshot ?? $this->cacheKeyData(['search' => $this->buildParams()]));
    }

    protected function generateFullResultCacheKey()
    {
        $data = $this->cacheSnapshot ?? $this->cacheKeyData(['search' => $this->buildParams()]);
        unset($data['search']['from'], $data['search']['size']);
        return $this->queryCacheKey($data + ['full_result' => true], 'full:');
    }

    protected function getPaginateCacheKey(int $page, int $perPage): string
    {
        $data = $this->cacheSnapshot ?? $this->cacheKeyData($this->pageRequests($page, $perPage));
        return $this->queryCacheKey($data + ['page' => $page, 'per_page' => $perPage]);
    }

    protected function indexCacheVersion(): int
    {
        return $this->indexCacheVersion ?? QueryCacheManager::version(self::indexCacheVersionKey($this->index));
    }

    protected static function indexCacheVersionKey(string $index): string
    {
        return 'es_index_cache_version:' . $index;
    }

    public static function clearIndexCache(string $index)
    {
        QueryCacheManager::invalidate($index, self::indexCacheVersionKey($index));
    }

    /**
     * 判断是否缓存完整结果集
     * @return bool
     */
    protected function shouldCacheFullResult()
    {
        // 结合类的配置和缓存策略判断
        return $this->cacheFullResult
            && $this->cacheStrategy !== 'no_full'
            && $this->limit <= $this->config['cache_full_result_threshold'];
    }

    /**
     * 对缓存的完整结果集应用分页
     */
    protected function applyPaginationToCachedResult(Collection $fullResult): Collection
    {
        $offset = $this->offset > 0 ? $this->offset : 0;
        // 未发送 size 时，普通搜索只返回前 10 条，缓存命中也应保持相同窗口。
        $limit = $this->limit > 0 ? $this->limit : 10;

        return $fullResult->slice($offset, $limit)->values();
    }

    /**
     * 动态计算锁过期时间（避免锁提前释放）
     * @return int
     */
    protected function determineLockTTL()
    {
        //基于缓存TTL的倍数（确保查询完成前锁不过期）
        $baseTtl = $this->determineCacheTTL();
        $factor = (float) ($this->config['lock_ttl_factor'] ?? 1.5);
        $lockTtl = (int) ($baseTtl * ($factor > 0 ? $factor : 1.5));

        //最小10秒，最大60秒（防止极端值）
        return max(10, min(60, $lockTtl));
    }

    /**
     * 根据缓存策略确定TTL
     */
    protected function determineCacheTTL(): int
    {
        switch ($this->cacheStrategy) {
            case 'short':
                return 60; // 1分钟
            case 'medium':
                return 300; // 5分钟
            case 'long':
                return 3600; // 1小时
            case 'custom':
                return $this->cacheTTL;
            case 'hot': // 热点数据
                return 60;
            case 'cold': // 冷数据
                return 3600;
            default:
                // 以 cache_ttl 为基准：复杂查询用基准值，简单查询放宽到 6 倍（默认 300 → 300/1800）
                $base = max(1, (int) $this->cacheTTL);
                return $this->isSimpleQuery() ? $base * 6 : $base;
        }
    }

    /**
     * 判断是否为简单查询
     */
    protected function isSimpleQuery(): bool
    {
        $boolQuery = $this->dsl['query']['bool'] ?? [];
        //存在复杂查询条件：should / filter / must_not
        if (!empty($boolQuery['should']) || !empty($boolQuery['filter']) || !empty($boolQuery['must_not'])) {
            return false;
        }
        //存在聚合
        if (!empty($this->aggregations)) {
            return false;
        }
        //存在脚本字段
        if (!empty($this->dsl['script_fields'])) {
            return false;
        }
        return true;
    }
}
