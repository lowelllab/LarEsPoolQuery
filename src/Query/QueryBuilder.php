<?php

namespace Lowell\EsQueryBuilder\Query;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\Capabilities;
use Lowell\EsQueryBuilder\Cache\CachesQueries;
use Lowell\EsQueryBuilder\Cache\MetadataCache;
use Lowell\EsQueryBuilder\Cache\ServerInfoCache;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Observability\FailureClassifier;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Pagination\PaginatesQueries;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * 一个实例对应一个查询。条件、映射、缓存、分页和执行模块共用该实例的状态，
 * 不持有指回构建器的服务对象，clone 后可独立修改查询。
 */
class QueryBuilder
{
    use BuildsConditions;
    use CachesQueries;
    use ExecutesQueries;
    use FieldMapping;
    use OptimizesQueries;
    use PaginatesQueries;

    private const QUERY_DEFAULTS = [
        'log_queries' => false,
        'throw_exceptions' => true,
        'cache_enabled' => false,
        'cache_ttl' => 300,
        'cache_prefix' => 'es_query_',
        'cache_scope' => '',
        'cache_strategy' => 'default',
        'cache_full_result_threshold' => 1000,
        'cache_max_rows' => null,
        'cache_max_bytes' => null,
        'cache_retry_max' => 3,
        'cache_retry_delay' => 200000,
        'lock_ttl_factor' => 1.5,
        'max_result_window' => 10000,
        'cursor_max_requests' => 100,
        'skip_bootstrap' => false,
        'like_prefers_keyword_subfield' => true,
        'like_preserve_whitespace' => false,
        'force_minimum_should_match' => true,
        'expected_version' => null,
        'server_info_ttl' => null,
        'server_info_cache_max_entries' => 32,
        'mapping_cache_max_entries' => 64,
        'mapping_cache_ttl' => 300,
    ];

    /** @var EsClientInterface */
    protected $client;
    protected $index;
    protected $config;
    protected $health = null;
    private ?array $serverInfo = null;
    private ?CapabilitiesInterface $capabilities = null;
    private $initialCacheVersion;
    protected $dsl = [];
    protected $select = [];
    protected $fieldAliases = [];
    protected $aggregations = [];
    protected $preference = null;

    // 保留旧版构建器的受保护属性，供已有子类使用。
    protected $wheres = [];
    protected $orders = [];

    /**
     * 构造函数
     *
     * @param EsClientInterface $client Elasticsearch客户端适配器
     * @param string $index 索引名称
     * @param array $config 配置选项
     */
    public function __construct(EsClientInterface $client, string $index, array $config = [])
    {
        $this->client = $client;
        $this->index = $index;
        $host = self::hostConfig('elasticsearch.query_builder', []);
        $host = is_array($host) ? $host : [];
        $this->config = array_replace(self::QUERY_DEFAULTS, array_intersect_key($host, self::QUERY_DEFAULTS), $config);
        $this->config['cursor_max_requests'] = SearchAfterPaginator::positiveInt(
            $this->config['cursor_max_requests'], 'cursor_max_requests',
        );
        $this->config['server_info_ttl'] = ServerInfoCache::ttl($client, $this->config['server_info_ttl']);
        foreach (['server_info_cache_max_entries', 'mapping_cache_max_entries', 'mapping_cache_ttl'] as $key) {
            $this->config[$key] = MetadataCache::nonNegativeInt($this->config[$key], $key);
        }
        foreach (['cache_max_rows', 'cache_max_bytes'] as $key) {
            if ($this->config[$key] !== null) {
                $this->config[$key] = MetadataCache::nonNegativeInt($this->config[$key], $key);
            }
        }
        $this->config['optimization'] = $this->optimizationOptions(
            $config['optimization'] ?? [],
            $host['optimization'] ?? [],
        );

        // 宿主可能直接传入 .env 字符串（"false" 是 truthy），统一归一为布尔
        $boolKeys = [
            'log_queries',
            'throw_exceptions',
            'cache_enabled',
            'skip_bootstrap',
            'force_minimum_should_match',
            'like_prefers_keyword_subfield',
            'like_preserve_whitespace',
        ];
        foreach ($boolKeys as $boolKey) {
            $this->config[$boolKey] = filter_var($this->config[$boolKey], FILTER_VALIDATE_BOOLEAN);
        }

        $this->initialCacheVersion = $this->version;
        $this->initializeQuery();
        $this->loadFieldsConfig();
        if (empty($this->config['skip_bootstrap'])) {
            $this->checkESVersion();
            $this->reloadFieldMapping();
        }
    }

    private function initializeQuery(): void
    {
        $this->mappingCheckedForConditions = false;
        $this->dynamicMappingChecked = false;
        $this->singleDocument = false;
        $this->includeIndex = false;
        $this->dsl['query'] = ['bool' => ['must' => [], 'should' => [], 'filter' => [], 'must_not' => []]];
        $this->useCache = $this->config['cache_enabled'];
        $this->cacheTTL = $this->config['cache_ttl'];
        $this->cacheStrategy = $this->config['cache_strategy'];
    }

    /** 仅使用已启动的宿主配置，避免仅安装 Illuminate 组件时依赖 Laravel 全局函数。 */
    private static function hostConfig(string $key, mixed $default = null): mixed
    {
        $app = Facade::getFacadeApplication();
        return $app?->bound('config') ? $app['config']->get($key, $default) : $default;
    }

    /** 检查 ES 版本兼容性 */
    protected function checkESVersion()
    {
        $this->loadServerInfo(false);
    }

    private function loadServerInfo(bool $force): void
    {
        try {
            $info = ServerInfoCache::read(
                $this->client, $this->config['cache_scope'], $this->config['server_info_ttl'], $force,
                $this->config['server_info_cache_max_entries'],
            );
            $esVersion = $info['version']['number'];
            $this->serverInfo = $info;
            $this->health = true;
            // 滚动升级期间允许相邻主版本暂时共存。预期版本是构建器配置，命中缓存时也要核对。
            $sdkMajor = EsClientFactory::sdkMajor($this->client);
            if ($sdkMajor !== null && preg_match('/^(\d+)\./', $esVersion, $matches)
                && (int) $matches[1] !== $sdkMajor) {
                $this->queryLog('warning', 'Elasticsearch PHP client and server major versions differ', [
                    'client_major' => $sdkMajor,
                    'server_version' => self::versionForLog($esVersion),
                ]);
            }
            $expected = $this->config['expected_version'] ?? null;
            if (!empty($expected) && version_compare($esVersion, (string) $expected, '!=')) {
                $this->queryLog('warning', 'ES version mismatch', [
                    'expected' => self::versionForLog($expected),
                    'actual' => self::versionForLog($esVersion),
                ]);
            }
        } catch (Throwable $e) {
            $this->serverInfo = null;
            $this->health = false;
            $this->queryFailure('query.health', $e);
        }
        $capabilities = $this->capabilities ?? $this->config['capabilities'] ?? null;
        if ($capabilities instanceof Capabilities) {
            $capabilities->rememberServerInfo($this->client, $this->serverInfo);
        }
    }

    /** 复用构造阶段的 info()，子查询和普通查询不会额外探测版本。 */
    public function capabilities(): CapabilitiesInterface
    {
        return $this->capabilities ??= $this->config['capabilities'] ?? new Capabilities(
            $this->client,
            $this->featureSettings(),
            $this->serverInfo,
        );
    }

    private function featureSettings(): array
    {
        $host = self::hostConfig('elasticsearch.features', []);
        $features = $this->config['features'] ?? [];
        if (!is_array($host) || !is_array($features)) {
            throw new InvalidArgumentException('features must be an array.');
        }
        return array_replace($host, $features);
    }

    /** 始终实时请求 info，同时刷新当前实例和后续构建器使用的版本信息。 */
    public function checkESHealth()
    {
        $previous = $this->serverInfo['cluster_uuid'] ?? null;
        $this->loadServerInfo(true);
        if ($this->health && !$this->config['skip_bootstrap']
            && ($this->mappingRetryPending || $previous !== ($this->serverInfo['cluster_uuid'] ?? null))) {
            $this->reloadFieldMapping();
        }
        return $this->health;
    }

    public function getHealth()
    {
        return $this->health;
    }

    /**
     * 切换到指定索引
     * @param string $index 索引名称
     * @return $this
     */
    public function switchIndex(string $index)
    {
        if ($index === $this->index && !$this->mappingRetryPending) {
            return $this;
        }
        // 在副本上解析目标，严格模式失败时保留原索引、映射和缓存版本。
        $target = clone $this;
        $target->index = $index;
        $target->indexCacheVersion = null;
        $target->loadFieldsConfig();
        $target->reloadFieldMapping();
        $this->index = $index;
        $this->indexCacheVersion = null;
        $this->fieldsConfig = $target->fieldsConfig;
        $this->copyFieldMappingFrom($target);
        return $this;
    }

    /**
     * 使用索引别名
     * @param string $alias 索引别名
     * @return $this
     */
    public function useAlias(string $alias)
    {
        return $this->switchIndex($alias);
    }

    /**
     * 获取当前使用的索引名称
     * @return string
     */
    public function getCurrentIndex()
    {
        return $this->index;
    }

    /** 使用约定的表名或表名与别名的组合作为索引名。 */
    public function from($table, $as = null)
    {
        return $this->switchIndex($as ? $table . '_' . $as : $table);
    }

    /** 闭包条件片段的扩展点。默认也保留子类，避免片段单独执行时丢失权限。 */
    protected function createChildQuery(array $config): self
    {
        return $this->freshQuery($config);
    }

    /**
     * 创建子查询构建器：继承 mapping，跳过 ES 往返。
     */
    protected function newSubBuilder(): self
    {
        $config = $this->config;
        $config['skip_bootstrap'] = true;
        $sub = $this->createChildQuery($config);
        $sub->serverInfo = $this->serverInfo;
        $sub->copyFieldMappingFrom($this);
        $sub->fieldsConfig = $this->fieldsConfig;
        $sub->useFieldPrefix($this->fieldPrefix);
        return $sub;
    }

    /**
     * 新的可执行查询保留子类构造时注入的授权、路由及客户端上下文。
     * 只清空本包的查询状态，沿用原始 skip_bootstrap，允许切换目标时正常加载映射。
     *
     * @return static
     */
    public function newQuery()
    {
        $query = $this->freshQuery($this->config);
        // 禁用缓存或绕过 LRU 时，自动映射的 INF 仅在原查询内有效。首次推断才重新加载。
        if (!$query->hasManualMapping() && $query->mappingExpires === INF) {
            $query->mappingExpires = 0;
        }
        return $query;
    }

    /** 宿主构造参数可能与基类不同，clone 保留子类状态且不触发额外的 ES 请求。 */
    private function freshQuery(array $config): static
    {
        $query = clone $this;
        $query->config = $config;
        $query->dsl = [];
        $query->initializeQuery();
        $query->select = $query->fieldAliases = $query->aggregations = [];
        $query->wheres = $query->orders = [];
        $query->preference = null;
        $query->offset = $query->limit = 0;
        $query->searchAfter = null;
        $query->cursorPage = false;
        $query->cacheFullResult = false;
        $query->allowFullResultRead = true;
        $query->dependencyGeneration = null;
        $query->version = $this->initialCacheVersion;
        $query->indexCacheVersion = null;
        $query->cacheSnapshot = null;
        $query->activeCache = null;
        return $query;
    }

    /**
     * 模拟 Laravel select：指定返回字段（对应 ES _source），支持字段别名
     * 支持格式: field_name 或 field_name as alias_name
     */
    public function select(...$fields)
    {
        [$selection, $aliases] = FieldProjection::parse(Arr::flatten($fields));
        self::checkIndexProjection($this->includeIndex, $aliases);
        $this->select = $selection;
        $this->fieldAliases = $aliases;

        return $this;
    }

    /**
     * 条件性添加查询约束（模拟 Laravel when 语法）
     * @param bool $condition 触发条件
     * @param \Closure $callback 条件为 true 时执行的回调（接收当前查询构建器实例）
     * @param \Closure|null $default 条件为 false 时执行的回调（可选）
     * @return $this
     */
    public function when(bool $condition, \Closure $callback, ?\Closure $default = null)
    {
        if ($condition) {
            // 条件为真时，执行回调（传入当前实例）
            $callback($this);
        } elseif ($default) {
            // 条件为假且有默认回调时，执行默认回调
            $default($this);
        }
        return $this;
    }

    /**
     * 模拟Laravel orderBy：对应 ES sort
     */
    public function orderBy(string $field, string $direction = 'asc')
    {
        $this->dsl['sort'][] = [$field => ['order' => strtolower($direction)]];
        return $this;
    }

    /**
     *  ES sort
     */
    public function esSort(array $sort)
    {
        $this->dsl['sort'][] = $sort;
        return $this;
    }

    public function getSort(): array
    {
        return $this->dsl['sort'] ?? [];
    }

    /**
     * 指定节点偏好设置
     *
     * @param string $preference 节点偏好设置字符串
     *        可选值：
     *        - _local: 优先使用本地节点
     *        - _primary: 只使用主节点
     *        - _primary_first: 优先使用主节点，如果不可用则使用副本节点
     *        - _only_node:nodeId: 只使用指定ID的节点
     *        - _prefer_node:nodeId: 优先使用指定ID的节点
     *        - _shards:2,3: 只使用指定的分片
     *        - custom_string: 使用自定义字符串，相同的字符串会路由到相同的节点
     * @return $this
     */
    public function preference(string $preference)
    {
        $this->preference = $preference;
        return $this;
    }

    /**
     * 添加脚本字段支持
     */
    public function addScriptField($name, $script)
    {
        $this->dsl['script_fields'][$name] = ['script' => $script];
        return $this;
    }

    /**
     * ES单字段去重
     */
    public function distinct(string $field)
    {
        $this->dsl['collapse'] = ['field' => $field];
        return $this;
    }

    protected function normalizeMinimumShouldMatch(array $dsl): array
    {
        return $this->config['force_minimum_should_match']
            ? QueryCompiler::normalizeMinimumShouldMatch($dsl)
            : $dsl;
    }

    private function compiledDsl(): array
    {
        $this->assertShouldSemanticsAreExplicit($this->dsl['query']['bool'] ?? [], 'query');
        return $this->normalizeMinimumShouldMatch($this->dsl);
    }

    /**
     * DSL 调试日志通道：宿主未配置 esdsl 通道时回退默认通道，日志本身不得影响查询。
     */
    protected function dslLogger(): LoggerInterface
    {
        try {
            if (!Log::getFacadeApplication()?->bound('log')) {
                return new NullLogger();
            }
            if (self::hostConfig('logging.channels.esdsl')) {
                return Log::channel('esdsl');
            }
            return Log::getFacadeRoot() ?? new NullLogger();
        } catch (Throwable $e) {
            return new NullLogger();
        }
    }

    /** 只输出数值版本号。部署标签和非法响应可能包含敏感文本。 */
    private static function versionForLog(mixed $version): ?string
    {
        return is_string($version) && preg_match('/^\d{1,5}(?:\.\d{1,5}){0,2}$/D', $version) ? $version : null;
    }

    /** @param 'debug'|'warning'|'error' $level */
    private function queryLog(string $level, string $message, array $context = []): void
    {
        try {
            $this->dslLogger()->{$level}($message, $context);
        } catch (Throwable) {
            // 日志通道的写入故障不应阻止查询或缓存返回。
        }
    }

    /** 只记录稳定的操作名与故障分类，原始异常留给调用方。 */
    private function queryFailure(string $operation, Throwable $error, bool $fallback = true): void
    {
        $metrics = ['error_type' => FailureClassifier::classify($error)];
        $this->queryLog('error', $fallback ? 'ES query fallback used' : 'ES query failed', [
            'operation' => $operation,
        ] + $metrics);
        if ($fallback) {
            Telemetry::forClient($this->client)->signal($operation, 'fallback', $metrics);
        }
    }

    /** 不序列化请求。即使子类加入自定义参数，也只能记录结构信息。 */
    private function debugRequest(string $message, array $params): void
    {
        if (!$this->config['log_queries']) {
            return;
        }
        $body = $params['body'] ?? [];
        $this->queryLog('debug', $message, [
            'cache_enabled' => $this->useCache,
            'has_sort' => isset($body['sort']),
            'has_aggregations' => isset($body['aggs']) || isset($body['aggregations']),
            'has_search_after' => isset($body['search_after']),
            'has_scroll' => isset($params['scroll']),
            'has_projection' => isset($params['_source']) || isset($body['_source']),
        ]);
    }

    protected function logQuery(array $params)
    {
        $this->debugRequest('ES query dispatch', $params);
    }

    public function getBindings()
    {
        return [];
    }

    public function setBindings(array $bindings, $type = 'where')
    {
        return $this;
    }

    public function addBinding($value, $type = 'where')
    {
        return $this;
    }

    public function join($table, $first, $operator = null, $second = null, $type = 'inner', $where = false)
    {
        throw new \RuntimeException('Elasticsearch does not support join operations', 501);
    }

    public function union($query, $all = false)
    {
        throw new \RuntimeException('Elasticsearch does not support union operations', 501);
    }

    public function unionAll($query)
    {
        throw new \RuntimeException('Elasticsearch does not support union operations', 501);
    }

    public function lockForUpdate()
    {
        throw new \RuntimeException('Elasticsearch does not support lock operations', 501);
    }

    public function sharedLock()
    {
        throw new \RuntimeException('Elasticsearch does not support lock operations', 501);
    }
}
