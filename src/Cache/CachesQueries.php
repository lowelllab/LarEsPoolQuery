<?php

namespace Lowell\EsQueryBuilder\Cache;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Collection;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPage;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use ReflectionMethod;
use Throwable;

/** @internal 将当前构建器的查询状态转换为缓存键和缓存策略。 */
trait CachesQueries
{
    protected $useCache = false;
    protected $cacheTTL = 300;
    protected $version = '1.0';
    protected $cacheStrategy = 'default';
    protected $cacheFullResult = false;
    // 未显式指定时保留旧行为，可读取其他查询写入的完整结果。
    private bool $allowFullResultRead = true;

    /** 保留原有的受保护属性，供子类指定索引版本。 */
    protected $indexCacheVersion = null;

    /**
     * 本次调用的请求和版本快照，供原有受保护的缓存键、重试钩子使用。
     * @var array{ttl:int, search:array, count?:array, index_cache_version:int,
     *     mapping_versions?:array<array{?int,?int}|null>, topology_version?:int,
     *     source_versions?:array<int>, ...}|null
     */
    private ?array $cacheSnapshot = null;
    private ?Repository $activeCache = null;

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
        $this->cacheFullResult = $this->allowFullResultRead = $cacheFull;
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
    private function pageData(int $page, int $perPage, callable $fetch): ?array
    {
        $requests = $this->pageRequests($page, $perPage);
        $load = fn () => $fetch($requests['search'], $requests['count'] ?? null);
        if (!$this->useCache || (!$this->cacheFullResult && $perPage > $this->config['cache_full_result_threshold'])) {
            return $load();
        }

        return $this->withCacheSnapshot($requests, function () use ($page, $perPage, $load, $requests) {
            $validPage = null;
            if ($this->cursorPage) {
                $width = SearchAfterPaginator::sortWidth($requests['search']['body']['sort']);
                $validPage = fn (array $items, array $meta) => SearchAfterPage::validCached(
                    $items, $meta, $perPage, $width, $this->searchAfter, $this->includeIndex,
                );
            }
            $cache = $this->resultCache($this->getPaginateCacheKey($page, $perPage), validPage: $validPage);
            return $cache->remember(
                $this->cacheSnapshot['ttl'],
                $this->determineLockTTL(),
                fn () => [$load(), false],
                fn () => $cache->retry(null, $this->config['cache_retry_max'], $this->config['cache_retry_delay'])
                    ?? $load(),
            );
        }, $load, paginate: true);
    }

    private function getCachedResults(): Collection
    {
        $params = $this->preparedParams();
        return $this->withCacheSnapshot(
            ['search' => $params],
            fn () => $this->readCachedResults($params),
            fn () => $this->processResults($this->searchResponse($params)),
        );
    }

    /**
     * 覆盖 processResults 的子类默认不缓存已处理的记录。需要复用时，请返回包含当前角色、
     * 权限及输出规则版本的稳定标识。相同标识必须保证同一请求的可见字段和处理方式一致。
     */
    protected function resultCacheScope(): ?string
    {
        return null;
    }

    private function resultCacheIdentity(): ?string
    {
        $scope = $this->resultCacheScope();
        if ($scope !== null) {
            return trim($scope) === '' ? null : hash('sha256', serialize([static::class, $scope]));
        }

        // 兼容入口和仅自定义 buildParams 的子类仍可共享默认结果。类名本身无法区分动态角色。
        $processor = new ReflectionMethod($this, 'processResults');
        return $processor->getDeclaringClass()->getName() === self::class ? 'default' : null;
    }

    private function withCacheSnapshot(array $requests, callable $callback, callable $fallback, bool $paginate = false): mixed
    {
        if ($this->health === false) {
            return $fallback();
        }

        $identity = $this->resultCacheIdentity();
        if ($identity === null) {
            return $fallback();
        }
        $dependencies = QueryDependencies::analyze($requests);
        $reason = $dependencies['bypass'];
        if ($reason === null && $dependencies['indices'] && $this->config['skip_bootstrap']) {
            // 无法知道 lookup 名是否指向其他物理索引。
            $reason = 'unresolved_lookup';
        }
        if ($reason !== null) {
            $this->cacheSignal($paginate, 'bypass', ['reason' => $reason]);
            return $fallback();
        }

        $previous = $this->cacheSnapshot;
        $previousCache = $this->activeCache;
        try {
            $this->activeCache = ClientCache::resolve($this->client) ?? throw new CacheUnavailable('No cache repository.');
            $this->cacheSnapshot = $this->cacheKeyData($requests, $identity, $dependencies['indices']);
            return $callback();
        } catch (CacheUnavailable) {
            $this->cacheSignal($paginate, 'error');
            $this->cacheSignal($paginate, 'fallback');
            return $fallback();
        } finally {
            $this->cacheSnapshot = $previous;
            $this->activeCache = $previousCache;
        }
    }

    private function resultCache(string $pageKey, ?string $fullKey = null, ?\Closure $validPage = null): QueryCacheManager
    {
        return new QueryCacheManager(
            $pageKey, $fullKey, $this->cacheSignal(...), $this->activeCache,
            $this->config['cache_max_rows'], $this->config['cache_max_bytes'],
            $this->config['log_queries'] || Telemetry::forClient($this->client)->enabled(),
            $validPage,
        );
    }

    /** 只记录状态、原因和数值指标，键和结果可能包含业务数据。 */
    private function cacheSignal(bool $page, string $outcome, array $metrics = []): void
    {
        $operation = $page ? 'cache.paginate' : 'cache.get';
        Telemetry::forClient($this->client)->signal($operation, $outcome, $metrics);
        $warning = $outcome === 'fallback' || $outcome === 'error';
        if ($warning || $this->config['log_queries']) {
            $this->queryLog($warning ? 'warning' : 'debug', 'ES query cache', compact('operation', 'outcome') + $metrics);
        }
    }

    private function readCachedResults(array $params): Collection
    {
        $cacheKey = $this->generateCacheKey();
        // 游标或子类改写的分页窗口无法用构建器的 offset / limit 在本地切片。
        $fullKey = $this->allowFullResultRead && $this->cacheStrategy !== 'no_full' && $this->canSliceFullResult($params)
            ? $this->generateFullResultCacheKey() : null;
        $cache = $this->resultCache($cacheKey, $fullKey);
        return $cache->remember(
            $this->cacheSnapshot['ttl'],
            $this->determineLockTTL(),
            function () use ($params) {
                $response = $this->searchResponse($params);
                $result = $this->processResults($response);
                return [$result, $this->shouldCacheFullResult() && $this->responseIsCompleteResult($response, $result)];
            },
            fn () => $this->retryGetCache($cacheKey, $fullKey),
            $this->applyPaginationToCachedResult(...),
        );
    }

    protected function retryGetCache(string $cacheKey, ?string $fullKey = null)
    {
        $hit = $this->resultCache($cacheKey, $fullKey)->retry(
            $this->applyPaginationToCachedResult(...),
            $this->config['cache_retry_max'],
            $this->config['cache_retry_delay'],
        );
        if ($hit !== null) {
            return $hit;
        }

        // 等待超时仍应返回真实数据。未取得锁的请求不回填，避免覆盖当前持有者。
        $params = $this->cacheSnapshot['search'] ?? $this->preparedParams();
        return $this->processResults($this->searchResponse($params));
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
        return is_int($total) && $result->count() === $total;
    }

    private function canSliceFullResult(array $params): bool
    {
        if (!empty($this->searchAfter) || isset($params['body']['search_after'])
            || isset($params['body']['from']) || isset($params['body']['size'])) {
            return false;
        }
        if ($this->limit <= 0) {
            if ($this->offset > 0) {
                return ($params['from'] ?? null) === $this->offset && ($params['size'] ?? 10) === 10;
            }
            return !isset($params['size']) && !isset($params['from']);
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

    /**
     * 缓存身份取决于子类处理后的请求，含 routing、动态过滤及分页计数请求。
     * @param array{search:array, count?:array} $requests
     * @param list<string>|null $lookupIndices
     */
    private function cacheKeyData(array $requests, ?string $identity = null, ?array $lookupIndices = null): array
    {
        $lookupIndices ??= QueryDependencies::analyze($requests)['indices'];
        $data = [
            // 旧条目可能包含被 URL 投影覆盖的宿主排除字段。
            'schema' => 9,
            'ttl' => $this->determineCacheTTL(),
            'result_policy' => $identity ?? $this->resultCacheIdentity(),
            'scope' => $this->cacheScopeKey(),
            'index' => $this->index,
            'index_cache_version' => $this->indexCacheVersion(),
            'version' => $this->version,
            'aliases' => $this->projectionIdentity($requests['search']),
        ] + $requests;
        // 避免更严格的策略读入其他进程写入的大条目。未配置限制时沿用原键。
        if ($this->config['cache_max_rows'] !== null || $this->config['cache_max_bytes'] !== null) {
            $data['payload_limits'] = [$this->config['cache_max_rows'], $this->config['cache_max_bytes']];
        }
        if ($this->fieldAliases) {
            // 带别名的旧缓存可能忽略了点路径，或已经覆盖了同名字段。
            $data['projection_version'] = 2;
        }
        // 物理索引名也可能已被复用为别名。共享映射失效后按当前绑定计算缓存键。
        if (empty($this->config['skip_bootstrap'])) {
            $this->bootstrapFieldMapping();
            $data['mapping_versions'][$this->index] = $this->mappingGeneration;
        }
        // 普通共享映射已包含拓扑版本，跳过引导或仅有进程内映射时单独核对。
        if ($this->config['skip_bootstrap'] || $this->mappingGeneration === null) {
            $data['topology_version'] = $this->versionForIndex(WriteCacheInvalidator::TOPOLOGY);
        }
        $sources = $this->mappingSources;
        $targets = $lookupIndices;
        foreach ($requests as $params) {
            // 子类也可能根据租户改写实际索引，写后失效必须覆盖该目标。
            foreach ((array) ($params['index'] ?? []) as $target) {
                if (is_string($target) && $target !== $this->index) {
                    $targets[] = $target;
                }
            }
        }
        $targets = array_values(array_diff(array_unique($targets), [$this->index]));
        // 主映射已经核对拓扑代次。只有本次请求的依赖副本复用它，后续查询重新检查。
        $topology = $this->mappingGeneration[1] ?? null;
        $generations = [];
        if ($targets && $topology !== null && $this->activeCache !== null && !$this->config['skip_bootstrap']) {
            $generations = QueryCacheManager::versions(array_map(QueryCacheManager::mappingKey(...), $targets), $this->activeCache);
        }
        foreach ($targets as $target) {
            $sources[] = $target;
            if (!$this->config['skip_bootstrap']) {
                // lookup 和改写后的目标也可以是别名。只在映射代次变化时解析其物理来源。
                $dependency = clone $this;
                $dependency->index = $target;
                if ($generations) {
                    $dependency->dependencyGeneration = [$generations[QueryCacheManager::mappingKey($target)], $topology];
                }
                try {
                    $dependency->bootstrapFieldMapping();
                } catch (Throwable $error) {
                    // 仅有搜索权限时仍可执行原请求，不缓存缺少来源的结果。
                    throw new CacheUnavailable('Cannot resolve cache dependency.', 0, $error);
                }
                $data['mapping_versions'][$target] = $dependency->mappingGeneration;
                array_push($sources, ...$dependency->mappingSources);
            }
        }
        if ($sources) {
            $sources = array_values(array_unique($sources));
            $keys = array_map(self::indexCacheVersionKey(...), $sources);
            $cache = $this->activeCache ?? ClientCache::resolve($this->client)
                ?? throw new CacheUnavailable('No cache repository.');
            $versions = QueryCacheManager::versions($keys, $cache);
            foreach ($sources as $i => $index) {
                $data['source_versions'][$index] = $versions[$keys[$i]];
            }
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
        return $this->queryCacheKey($this->cacheSnapshot ?? $this->cacheKeyData(['search' => $this->preparedParams()]));
    }

    protected function generateFullResultCacheKey()
    {
        $data = $this->cacheSnapshot ?? $this->cacheKeyData(['search' => $this->preparedParams()]);
        unset($data['search']['from'], $data['search']['size']);
        return $this->queryCacheKey($data + ['full_result' => true], 'full:');
    }

    protected function getPaginateCacheKey(int $page, int $perPage): string
    {
        $data = $this->cacheSnapshot ?? $this->cacheKeyData($this->pageRequests($page, $perPage));
        return $this->queryCacheKey($data + [
            'page' => $page, 'per_page' => $perPage,
            'cursor_max_requests' => $this->cursorPage ? $this->config['cursor_max_requests'] : null,
        ]);
    }

    protected function indexCacheVersion(): int
    {
        return $this->indexCacheVersion ?? $this->versionForIndex($this->index);
    }

    private function versionForIndex(string $index): int
    {
        return QueryCacheManager::version(
            self::indexCacheVersionKey($index), $this->activeCache ?? ClientCache::resolve($this->client),
        );
    }

    protected static function indexCacheVersionKey(string $index): string
    {
        return QueryCacheManager::indexKey($index);
    }

    public static function clearIndexCache(string $index)
    {
        foreach (ClientCache::all() as $cache) {
            QueryCacheManager::invalidate($index, QueryCacheManager::mappingKey($index), $cache);
            self::clearIndexCacheIn($index, $cache);
        }
    }

    /** 供持久化补偿任务使用。只轮换指定客户端的版本，不重放 ES 写入，不再触发入队回调。 */
    public static function retryCacheInvalidation(object $client, string $index): bool
    {
        $cache = ClientCache::resolve($client);
        if ($cache === null) {
            return false;
        }
        self::clearMappingCache($index === WriteCacheInvalidator::TOPOLOGY ? null : $index);
        $mapping = $index === WriteCacheInvalidator::TOPOLOGY
            || QueryCacheManager::invalidate($index, QueryCacheManager::mappingKey($index), $cache);
        $result = QueryCacheManager::invalidate($index, self::indexCacheVersionKey($index), $cache);
        return $mapping && $result;
    }

    /** @internal 管理器写入只失效对应客户端使用的缓存。 */
    public static function clearIndexCacheIn(string $index, Repository $cache, ?object $client = null): void
    {
        QueryCacheManager::invalidate($index, self::indexCacheVersionKey($index), $cache, $client);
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
        $baseTtl = $this->cacheSnapshot['ttl'] ?? $this->determineCacheTTL();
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
