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

    /** 仅在同一次计算分页键和完整结果键时共享版本。 */
    protected $indexCacheVersion = null;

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
        if (!$this->useCache || (!$this->cacheFullResult && $perPage > $this->config['cache_full_result_threshold'])) {
            return $fetch();
        }

        $key = $this->getPaginateCacheKey($page, $perPage);
        return Cache::remember($key, $this->cacheTTL, $fetch);
    }

    private function getCachedResults(): Collection
    {
        // 同一个 builder 可能在 clearIndexCache() 之后复用。
        $this->indexCacheVersion = $this->indexCacheVersion();
        try {
            $cacheKey = $this->generateCacheKey();
            // 按 offset 进行本地切片无法恢复 search_after 的位置。
            $fullKey = empty($this->searchAfter) ? $this->generateFullResultCacheKey() : null;
        } finally {
            $this->indexCacheVersion = null;
        }
        $cache = new QueryCacheManager($cacheKey, $fullKey);
        $hit = $cache->read($this->applyPaginationToCachedResult(...));
        if ($hit !== null) {
            if ($this->config['log_queries']) {
                $this->dslLogger()->debug('ES cache hit', ['key' => $cacheKey, 'index' => $this->index]);
            }
            return $hit;
        }

        $result = $cache->withLock($this->determineLockTTL(), function () use ($cache, $cacheKey) {
            $response = $this->client->search($this->buildParams());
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
        $result = $this->processResults($this->client->search($this->buildParams()));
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

    private function queryCacheKey(array $pagination, string $prefix = ''): string
    {
        $data = [
            'index' => $this->index,
            'index_cache_version' => $this->indexCacheVersion(),
            'version' => $this->version,
            'dsl' => $this->compiledDsl(),
            'aggregations' => $this->aggregations,
            'select' => $this->select,
            'aliases' => $this->fieldAliases,
            'preference' => $this->preference,
        ] + $pagination;
        // 切换别名后复用原查询对象，也要根据当前的物理索引计算缓存键。
        if ($this->mappingSources && empty($this->config['skip_bootstrap'])) {
            $this->bootstrapFieldMapping();
        }
        foreach ($this->mappingSources as $index) {
            $data['source_versions'][$index] = QueryCacheManager::version(self::indexCacheVersionKey($index));
        }
        return $this->config['cache_prefix'] . $prefix . md5(json_encode($data));
    }

    protected function generateCacheKey()
    {
        return $this->queryCacheKey([
            'offset' => $this->offset,
            'limit' => $this->limit,
            'search_after' => $this->searchAfter,
        ]);
    }

    protected function generateFullResultCacheKey()
    {
        return $this->queryCacheKey(['full_result' => true], 'full:');
    }

    protected function getPaginateCacheKey(int $page, int $perPage): string
    {
        return $this->queryCacheKey([
            'page' => $page,
            'per_page' => $perPage,
            'search_after' => $this->searchAfter,
        ]);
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
        $limit = $this->limit > 0 ? $this->limit : $fullResult->count();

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
