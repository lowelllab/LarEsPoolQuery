<?php

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\CacheUnavailable;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\MetadataCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Cache\QueryDependencies;
use Lowell\EsQueryBuilder\Cache\ServerInfoCache;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Throwable;
use WeakMap;

/**
 * Mapping 的进程缓存、字段解析和类型规则。
 * 保留受保护的解析钩子，允许应用按字段定制规则。
 * @internal
 */
trait FieldMapping
{
    protected $fieldsConfig = [];
    private $fieldPrefix = '';
    protected $esFieldMapping = [];
    protected $fieldAnalyzers = [];
    /** @var list<string> 通过别名查询时，记录 getMapping 返回的物理索引。 */
    private array $mappingSources = [];
    /** @var array<string, array{type?:true, keyword?:true, alias?:true}> 仅记录影响字段推断的差异。 */
    private array $mappingConflicts = [];
    /** @var array<string, int> 仅部分物理索引已映射的字段，后续写入可能引入冲突。 */
    private array $partialMappingFields = [];

    /** @var WeakMap<EsClientInterface, MetadataCache>|null */
    protected static $mappingCache = null;
    private static int $mappingRevision = 0;
    private ?int $loadedMappingRevision = null;
    /** @var array{?int,?int}|null */
    private ?array $mappingGeneration = null;
    /** @var array{int,int}|null 仅供解析本次查询中其他目标的临时副本消费一次。 */
    private ?array $dependencyGeneration = null;
    private bool $mappingCheckedForConditions = false;
    private bool $dynamicMappingChecked = false;
    private float $mappingExpires = INF;
    /** 自动加载未成功时保留重试标志，与主动跳过引导、手动映射区分。 */
    private bool $mappingRetryPending = false;

    private function hasManualMapping(): bool
    {
        return $this->loadedMappingRevision === null && !$this->mappingRetryPending;
    }

    /** 旧实例按需重新访问共享缓存，未失效的条目不会重新请求 ES。 */
    private function refreshInvalidatedMapping(): void
    {
        // skip_bootstrap 的独立查询没有自动映射；闭包则可能继承父查询尚未检查的自动映射。
        if ($this->hasManualMapping()) {
            return;
        }
        // 仅实际推断字段的条件检查代次。进程内失效和失败重试始终优先。
        if ($this->loadedMappingRevision !== self::$mappingRevision) {
            $this->bootstrapFieldMapping();
        } elseif (!$this->mappingCheckedForConditions) {
            if (hrtime(true) / 1e9 >= $this->mappingExpires) {
                $this->bootstrapFieldMapping();
            } elseif (QueryDependencies::singleIndex($this->index)) {
                $this->resolveFieldMapping(checkGenerationOnly: true);
            }
        }
    }

    /**
     * 加载并缓存 index mapping（进程内）。
     */
    protected function bootstrapFieldMapping(): void
    {
        if ($this->activeCache !== null && $this->hasManualMapping()) {
            // 手动映射只定义字段规则。结果缓存仍须核实真实索引来源，不能覆盖调用方的推断规则。
            $metadata = clone $this;
            $metadata->resolveFieldMapping();
            $this->mappingGeneration = $metadata->mappingGeneration;
            $this->mappingSources = $metadata->mappingSources;
            return;
        }
        $this->resolveFieldMapping();
    }

    private function resolveFieldMapping(bool $checkGenerationOnly = false): void
    {
        $revision = self::$mappingRevision;
        $cache = $this->activeCache ?? ClientCache::resolve($this->client);
        $generation = null;
        $reusable = QueryDependencies::singleIndex($this->index);
        if ($cache === null && ClientCache::hasCache($this->client)) {
            // 仓库未恢复，无法区分旧绑定与尚未建立版本的映射。
            $reusable = false;
        } elseif ($reusable && $cache !== null) {
            try {
                $generation = $this->dependencyGeneration
                    ?? QueryCacheManager::mappingGeneration($this->index, $cache, $this->useCache);
                $this->dependencyGeneration = null;
            } catch (CacheUnavailable $error) {
                if ($this->activeCache !== null) {
                    throw $error;
                }
                // 元数据版本不可读时仍允许直接查询，但不能沿用或发布未经确认的进程映射。
                $reusable = false;
            }
        }
        // 支持共享锁的仓库即使关闭结果缓存也维护代次，其余仓库可能在首次写入后才有版本键。
        // 复用刚读到的代次，未变化时不访问 LRU，也不重复请求 Mapping。
        if ($checkGenerationOnly && $reusable && $revision === self::$mappingRevision
            && $generation === $this->mappingGeneration) {
            return;
        }
        $this->loadAutomaticMapping($revision, $generation, $reusable);
    }

    /**
     * 普通更新只轮换物理索引的结果版本。仅在推断缺失或部分映射的字段时检查这些版本，
     * 同一查询的所有字段共享一次检查。必须先取版本再取 Mapping，防止将旧响应标为新版本。
     */
    private function checkDynamicMapping(string $field): bool
    {
        if ($this->dynamicMappingChecked || $this->hasManualMapping() || !isset($this->mappingGeneration[1])
            || (!isset($this->partialMappingFields[$field])
                && self::findMappedField($this->esFieldMapping, explode('.', $field)) !== null)) {
            return $this->dynamicMappingChecked;
        }
        $revision = self::$mappingRevision;
        $cache = ClientCache::resolve($this->client);
        $versions = null;
        if ($cache !== null) {
            try {
                $sources = $this->mappingSources ?: [$this->index];
                $versions = QueryCacheManager::versions(array_map(QueryCacheManager::indexKey(...), $sources), $cache);
            } catch (CacheUnavailable) {
                // 无法确认写入版本时，直读 ES，不覆盖可供其他请求复用的映射。
            }
        }
        $this->loadAutomaticMapping($revision, $this->mappingGeneration, $versions !== null, $versions);
        return true;
    }

    private function loadAutomaticMapping(int $revision, ?array $generation, bool $reusable, ?array $versions = null): void
    {
        $this->dynamicMappingChecked = false;
        try {
            if ($reusable && $revision === self::$mappingRevision) {
                self::$mappingCache ??= new WeakMap();
                $local = self::$mappingCache[$this->client] ??= new MetadataCache();
                $result = $local->remember(
                    $this->cacheScopeKey() . ':' . $this->index,
                    $this->config['mapping_cache_max_entries'],
                    $this->config['mapping_cache_ttl'],
                    fn () => $this->fetchMapping() + ['write_versions' => $versions],
                    $generation,
                    $versions === null ? null : static fn (array $entry) => $entry['write_versions'] === $versions,
                );
                $entry = $result['value'];
                $this->esFieldMapping = $entry['mappings'];
                $this->fieldAnalyzers = $entry['analyzers'];
                $this->mappingSources = $entry['sources'];
                $this->mappingConflicts = $entry['conflicts'];
                $this->partialMappingFields = $entry['partial'];
                $this->mappingExpires = $result['expires'];
            } else {
                $this->fetchMapping();
            }
        } catch (Throwable $error) {
            $this->resetFieldMapping();
            $this->mappingRetryPending = true;
            if ($this->activeCache !== null && !$this->config['throw_exceptions'] && !($error instanceof InvalidArgumentException)) {
                // 无法确认别名来源时，允许已编译的请求直接查询，但不能发布结果缓存。
                throw new CacheUnavailable('Cannot resolve query mapping.', 0, $error);
            }
            throw $error;
        }
        $this->mappingGeneration = $generation;
        $this->loadedMappingRevision = $revision;
        $this->mappingRetryPending = false;
    }

    private function fetchMapping(): array
    {
        $this->loadFieldMapping($this->client->getMapping(['index' => $this->index]));
        return [
            'index' => $this->index,
            'mappings' => $this->esFieldMapping,
            'analyzers' => $this->fieldAnalyzers,
            'sources' => $this->mappingSources,
            'conflicts' => $this->mappingConflicts,
            'partial' => $this->partialMappingFields,
        ];
    }

    /** 当前进程中该客户端的累计计数，不触发 ES 请求，不暴露索引、凭据或作用域。 */
    public static function metadataCacheStats(EsClientInterface $client): array
    {
        return [
            'server_info' => ServerInfoCache::stats($client),
            'mapping' => (self::$mappingCache[$client] ?? new MetadataCache())->stats(),
        ];
    }

    /**
     * @param string|null $index null 时清空全部
     */
    public static function clearMappingCache(?string $index = null): void
    {
        ++self::$mappingRevision;
        // 原有静态 API 只有索引名。跨作用域清理同名索引及其别名，不能遗漏写后失效。
        $matches = $index === null ? null : static fn ($entry) =>
            $entry['index'] === $index || in_array($index, $entry['sources'], true);
        foreach (self::$mappingCache ?? [] as $local) {
            $local->invalidate($matches);
        }
    }

    private function copyFieldMappingFrom(self $source): void
    {
        $this->mappingCheckedForConditions = $source->mappingCheckedForConditions;
        $this->dynamicMappingChecked = $source->dynamicMappingChecked;
        $this->mappingGeneration = $source->mappingGeneration;
        $this->mappingExpires = $source->mappingExpires;
        $this->loadedMappingRevision = $source->loadedMappingRevision;
        $this->mappingRetryPending = $source->mappingRetryPending;
        $this->esFieldMapping = $source->esFieldMapping;
        $this->fieldAnalyzers = $source->fieldAnalyzers;
        $this->mappingSources = $source->mappingSources;
        $this->mappingConflicts = $source->mappingConflicts;
        $this->partialMappingFields = $source->partialMappingFields;
    }

    /** 闭包和批量条件成功后复用本次推断的映射，避免后续条件重复加载或混用不同代次。 */
    private function acceptConditionMapping(self $query): void
    {
        if ((!$this->mappingCheckedForConditions || (!$this->dynamicMappingChecked && $query->dynamicMappingChecked)
                || $this->loadedMappingRevision !== $query->loadedMappingRevision)
            && $query->mappingCheckedForConditions && !$query->hasManualMapping() && !$this->hasManualMapping()
            && $this->index === $query->index && $this->client === $query->client) {
            $this->copyFieldMappingFrom($query);
        }
    }

    private function resetFieldMapping(): void
    {
        $this->mappingCheckedForConditions = false;
        $this->dynamicMappingChecked = false;
        $this->mappingExpires = INF;
        $this->mappingGeneration = null;
        $this->loadedMappingRevision = null;
        $this->mappingRetryPending = false;
        $this->esFieldMapping = [];
        $this->fieldAnalyzers = [];
        $this->mappingSources = [];
        $this->mappingConflicts = [];
        $this->partialMappingFields = [];
    }

    /** 索引/别名变更后重新加载 mapping，避免沿用上一个索引的字段类型与分析器。 */
    protected function reloadFieldMapping(): void
    {
        $this->resetFieldMapping();
        if (!empty($this->config['skip_bootstrap'])) {
            return;
        }
        $this->mappingRetryPending = true;
        try {
            $this->bootstrapFieldMapping();
        } catch (Throwable $e) {
            $fallback = !$this->config['throw_exceptions'] && !($e instanceof InvalidArgumentException);
            $this->queryFailure('query.mapping', $e, $fallback);
            if (!$fallback) {
                throw $e;
            }
        }
    }

    /**
     * 加载字段配置
     */
    protected function loadFieldsConfig()
    {
        // 索引名可含点号，不能将索引名拼到 Laravel 配置路径中。
        $config = self::hostConfig('es-fields', []);
        $config = is_array($config) ? $config : [];
        $target = $this->index;
        $prefix = self::hostConfig('elasticsearch.prefix', '');
        if (!isset($config[$target]) && is_string($prefix) && $prefix !== '' && str_starts_with($target, $prefix)) {
            $target = substr($target, strlen($prefix));
        }
        $this->fieldsConfig = is_array($config[$target] ?? null) ? $config[$target] : [];
    }

    /**
     * @param string $prefix
     * @return $this
     * 指定 nested 子查询的字段前缀。
     */
    public function useFieldPrefix(string $prefix)
    {
        $this->fieldPrefix = $prefix;
        return $this;
    }

    /**
     * 应用 nested 闭包的字段前缀（whereNested 时子构建器持有 path 前缀）
     */
    protected function qualifyField(string $field): string
    {
        if (trim($field) === '') {
            throw new InvalidArgumentException('Expected a non-empty field name.');
        }
        if ($this->fieldPrefix === '') {
            return $field;
        }
        if (str_starts_with($field, $this->fieldPrefix . '.')) {
            return $field;
        }
        return $this->fieldPrefix . '.' . $field;
    }

    /** 多字段搜索只补前缀，保留字段名上的权重和通配符。 */
    private function qualifySearchFields(mixed $fields): array
    {
        $fields = is_string($fields) ? [$fields] : $fields;
        if (!is_array($fields) || $fields === []) {
            throw new InvalidArgumentException('Search requires a non-empty list of fields.');
        }
        $qualified = [];
        foreach ($fields as $field) {
            if (!is_string($field)) {
                throw new InvalidArgumentException('Search fields must be non-empty strings.');
            }
            $qualified[] = $this->qualifyField($field);
        }
        return $qualified;
    }

    /**
     * wildcard / like 的目标字段：text 有 keyword 子字段时改打子字段。
     * 可用 like_prefers_keyword_subfield=false 关闭。
     */
    protected function wildcardTargetField(string $field, array $queryRule): string
    {
        if (!($this->config['like_prefers_keyword_subfield'] ?? true)) {
            return $field;
        }
        if (($queryRule['type'] ?? null) !== 'text' || empty($queryRule['has_keyword_subfield'])) {
            return $field;
        }
        // 缺少别名的来源也可能含有同名真实字段。改写后会把这些来源的记录也纳入查询。
        if (isset($queryRule['alias_target'], $this->partialMappingFields[$field])) {
            throw new InvalidArgumentException(
                "Cannot rewrite field alias \"{$field}\" to a keyword subfield across partially mapped indices."
            );
        }
        $subfield = $queryRule['keyword_subfield'] ?? null;
        return is_string($subfield) && $subfield !== '' ? $subfield : $field;
    }

    /**
     * 获取字段的原始映射配置（支持嵌套字段）
     *
     * @param string $field
     * @return array
     */
    protected function getFieldMapping(string $field): array
    {
        $parts = explode('.', $field);
        $mapped = self::findMappedField($this->esFieldMapping, $parts);
        if ($mapped !== null) {
            return $mapped;
        }
        // 仅在缺失字段时按完整字段名查找后备，不修改共享的 ES 映射或冲突记录。
        if ($this->fieldsConfig) {
            $configured = $this->fieldsConfig[$field]
                ?? self::findMappedField(['properties' => $this->fieldsConfig], $parts);
            if (is_array($configured) && is_string($configured['type'] ?? null)) {
                return $configured;
            }
        }
        $this->queryLog('warning', 'Field not found in ES mapping');
        return [];
    }

    /** 同时支持 properties 下的对象字段与 fields 下的 multi-fields。 */
    private static function findMappedField(array $mapping, array $parts): ?array
    {
        foreach ($parts as $part) {
            $mapping = $mapping['properties'][$part] ?? $mapping['fields'][$part] ?? null;
            if (!is_array($mapping)) {
                return null;
            }
        }
        return $mapping;
    }

    /**
     * 解析multi-fields子字段信息
     *
     * @param string $field 主字段名
     * @param array $fieldMapping 主字段映射配置
     * @return array 结构化的子字段信息（键为子字段名，值为详细配置）
     */
    protected function parseSubfields(string $field, array $fieldMapping): array
    {
        $subfields = [];

        if (empty($fieldMapping['fields'])) {
            return $subfields;
        }

        foreach ($fieldMapping['fields'] as $subfieldName => $subfieldConfig) {
            // 递归获取子字段的查询规则（确保子字段类型也能被正确解析）
            $subfieldFullName = "{$field}.{$subfieldName}";
            $subfieldRule = $this->getQueryRuleByFieldType($subfieldFullName);
            $subfields[$subfieldName] = array_merge([
                'name' => $subfieldFullName,
                'type' => $subfieldConfig['type'] ?? '',
                'analyzer' => $subfieldConfig['analyzer'] ?? null,
                'search_analyzer' => $subfieldConfig['search_analyzer'] ?? null,
            ], $subfieldRule);
        }

        return $subfields;
    }

    /**
     * 获取嵌套字段的属性列表
     *
     * @param string $field
     * @return array
     */
    protected function getNestedProperties(string $field): array
    {
        $fieldMapping = $this->getFieldMapping($field);
        $properties = $fieldMapping['properties'] ?? [];

        // 只返回属性名列表（避免深层嵌套导致的性能问题）
        return array_keys($properties);
    }

    /**
     * 格式化日期格式（将数组转换为ES查询支持的逗号分隔字符串）
     *
     * @param array|string $formats
     * @return string
     */
    protected function formatDateFormats($formats): string
    {
        if (is_string($formats)) {
            return $formats;
        }

        return implode(',', $formats);
    }

    /**
     * 根据字段在ES中的实际mapping获取对应的查询规则
     * 优先使用ES实际映射信息，确保查询规则与实际索引结构一致
     *
     * @param string $field 字段名（支持嵌套字段，如"product_param.name"）
     * @return array 查询规则配置
     */
    protected function getQueryRuleByFieldType(string $field): array
    {
        //从映射中获取字段实际配置（支持嵌套字段解析）
        $fieldMapping = $this->getFieldMapping($field);
        $target = $field;
        if (($fieldMapping['type'] ?? null) === 'alias') {
            $target = $fieldMapping['path'] ?? null;
            if (!is_string($target) || trim($target) === '') {
                throw new InvalidArgumentException("Missing mapping alias target for field \"{$field}\".");
            }
            // 多来源映射必须用该别名所在索引的定义。单索引和手动后备规则按需查找。
            $fieldMapping = $fieldMapping['_target'] ?? $this->getFieldMapping($target);
            if (!is_array($fieldMapping) || !self::isAliasTarget($fieldMapping)) {
                throw new InvalidArgumentException("Invalid mapping alias target for field \"{$field}\".");
            }
        }
        $fieldType = $fieldMapping['type'] ?? 'text'; //默认按文本处理

        //基础规则初始化
        $rule = [
            'field' => $field,
            'type' => $fieldType,
            'supports' => [],
            'default_operator' => 'term', //默认操作符
        ];
        if ($target !== $field) {
            $rule['alias_target'] = $target;
        }

        //根据字段类型配置支持的查询操作和默认行为
        switch ($fieldType) {
            case 'keyword':
                $rule['supports'] = ['term', 'terms', 'range', 'exists', 'wildcard', 'prefix', 'regexp'];
                $rule['exact_match'] = true;
                $rule['normalizer'] = $fieldMapping['normalizer'] ?? null;
                $rule['default_operator'] = 'term';
                break;

            case 'long':
            case 'integer':
            case 'short':
            case 'byte':
            case 'double':
            case 'float':
                $rule['supports'] = ['term', 'terms', 'range', 'exists', 'gt', 'lt', 'gte', 'lte'];
                $rule['numeric'] = true;
                $rule['coerce'] = $fieldMapping['coerce'] ?? true; // 是否允许类型自动转换
                $rule['default_operator'] = 'term';
                break;

            case 'text':
                // ES 可以直接搜索字段别名，但不会为别名生成同名 multi-fields。
                $subfields = $this->parseSubfields($target, $fieldMapping);

                //提取主字段分析器信息
                $rule['analyzer'] = $fieldMapping['analyzer'] ?? null;
                $rule['search_analyzer'] = $fieldMapping['search_analyzer'] ?? null;
                $rule['search_quote_analyzer'] = $fieldMapping['search_quote_analyzer'] ?? null;

                //文本字段核心配置
                $rule['supports'] = ['match', 'match_phrase', 'match_phrase_prefix', 'multi_match',
                    'range', 'exists', 'prefix', 'wildcard', 'regexp', 'query_string'];
                $rule['subfields'] = $subfields;
                $rule['has_keyword_subfield'] = isset($subfields['keyword']);
                $rule['keyword_subfield'] = $subfields['keyword']['name'] ?? null;
                $rule['default_operator'] = 'match';
                break;

            case 'date':
                $rule['supports'] = ['term', 'terms', 'range', 'exists'];
                $rule['numeric'] = true; //日期在ES内部以数值存储
                $rule['format'] = $this->formatDateFormats($fieldMapping['format'] ?? ['yyyy-MM-dd HH:mm:ss']);
                $rule['default_operator'] = 'range';
                break;

            case 'nested':
                $rule['supports'] = ['nested'];
                $rule['properties'] = $this->getNestedProperties($field);
                $rule['include_in_parent'] = $fieldMapping['include_in_parent'] ?? false;
                $rule['include_in_root'] = $fieldMapping['include_in_root'] ?? false;
                $rule['default_operator'] = 'nested';
                break;

            case 'object':
                $rule['supports'] = ['term', 'match', 'range', 'exists'];
                $rule['properties'] = $this->getNestedProperties($field);
                $rule['default_operator'] = 'term';
                break;

            case 'boolean':
                $rule['supports'] = ['term', 'exists'];
                $rule['default_operator'] = 'term';
                break;

            case 'ip':
                $rule['supports'] = ['term', 'terms', 'range', 'exists', 'prefix'];
                $rule['default_operator'] = 'term';
                break;

            case 'geo_point':
                $rule['supports'] = ['geo_distance', 'geo_bounding_box', 'geo_polygon', 'exists'];
                $rule['default_operator'] = 'geo_distance';
                break;

            default:
                //未知类型默认支持基础操作
                $rule['supports'] = ['term', 'match', 'range', 'exists'];
                $rule['unknown_type'] = true;
                $rule['default_operator'] = 'match';
                $this->queryLog('warning', 'Unknown field type in mapping');
        }
        return $rule;
    }

    /**
     * @param array $mapping
     * @return $this
     * 加载 mapping（在使用 builder 前调用）
     */
    public function loadFieldMapping(array $mapping): self
    {
        $this->mappingExpires = INF;
        $this->mappingGeneration = null;
        $this->loadedMappingRevision = null;
        // ES 没有保证响应顺序。同一字段以稳定顺序记录元数据，再合并各索引独有的字段。
        ksort($mapping, SORT_STRING);
        $this->mappingSources = array_values(array_diff(array_map('strval', array_keys($mapping)), [$this->index]));
        $this->mappingConflicts = [];
        $this->partialMappingFields = [];
        $total = count($mapping);
        $first = array_shift($mapping);
        $this->esFieldMapping = $first['mappings'] ?? [];
        if ($total > 1) {
            $counts = [];
            $this->esFieldMapping['properties'] = $this->resolveMappedPaths($this->esFieldMapping, $counts);
            foreach ($mapping as $index) {
                $fields = $this->resolveMappedPaths($index['mappings'] ?? [], $counts);
                $this->mergeMappedFields($this->esFieldMapping['properties'], $fields);
            }
            $this->partialMappingFields = array_filter($counts, static fn (int $count) => $count < $total);
        }
        $this->fieldAnalyzers = [];
        $this->flattenFieldMapping('', $this->esFieldMapping['properties'] ?? []);
        $this->mappingRetryPending = false;
        return $this;
    }

    private static function isAliasTarget(array $definition): bool
    {
        $type = $definition['type'] ?? null;
        return is_string($type) && !in_array($type, ['', 'alias', 'object', 'nested'], true);
    }

    /** 在合并前按物理索引解析别名。另一来源可能有同名目标，但定义与本别名无关。 */
    private function resolveMappedPaths(array $root, array &$counts, string $prefix = '', ?array $fields = null): array
    {
        $fields ??= $root['properties'] ?? [];
        foreach ($fields as $name => $definition) {
            $path = $prefix . $name;
            $counts[$path] = ($counts[$path] ?? 0) + 1;
            if (($definition['type'] ?? null) === 'alias') {
                $target = $definition['path'] ?? null;
                $resolved = is_string($target) && trim($target) !== ''
                    ? self::findMappedField($root, explode('.', $target)) : null;
                if ($resolved === null || !self::isAliasTarget($resolved)) {
                    $this->mappingConflicts[$path]['alias'] = true;
                } else {
                    $fields[$name]['_target'] = $resolved;
                }
                continue;
            }
            foreach (['properties', 'fields'] as $key) {
                if (isset($definition[$key])) {
                    $children = $this->resolveMappedPaths($root, $counts, $path . '.', $definition[$key]);
                    if ($children !== $definition[$key]) {
                        $fields[$name][$key] = $children;
                    }
                }
            }
        }
        return $fields;
    }

    /** 某索引未映射该字段时，按其余索引的定义推断。分析器由 ES 按索引选择。 */
    private function mergeMappedFields(array &$fields, array $additional, string $prefix = ''): void
    {
        foreach ($additional as $name => $definition) {
            if (!isset($fields[$name])) {
                $fields[$name] = $definition;
                continue;
            }
            $field = $prefix . $name;
            $current = $fields[$name];
            $left = $current['_target'] ?? $current;
            $right = $definition['_target'] ?? $definition;
            if (self::mappingFamily($left) !== self::mappingFamily($right)) {
                $this->mappingConflicts[$field]['type'] = true;
            }
            if (($left['type'] ?? null) === 'text'
                && (($left['fields']['keyword']['type'] ?? null) !== ($right['fields']['keyword']['type'] ?? null)
                    || (isset($left['fields']['keyword']) && ($current['path'] ?? $field) !== ($definition['path'] ?? $field)))) {
                $this->mappingConflicts[$field]['keyword'] = true;
            }
            foreach (['properties', 'fields'] as $key) {
                if (isset($definition[$key])) {
                    $fields[$name][$key] ??= [];
                    $this->mergeMappedFields($fields[$name][$key], $definition[$key], $field . '.');
                }
            }
        }
    }

    private static function mappingFamily(array $definition): string
    {
        $type = $definition['type'] ?? 'object';
        return match ($type) {
            'byte', 'short', 'integer', 'long', 'float', 'double' => 'numeric',
            default => $type,
        };
    }

    /** 只阻止无法唯一推断的操作，显式 term / match 和其他无关字段仍可使用。 */
    private function assertCompatibleMapping(string $field, string $operator): bool
    {
        $this->refreshInvalidatedMapping();
        $checked = $this->checkDynamicMapping($field);
        $conflict = $this->mappingConflicts[$field] ?? null;
        if (isset($conflict['alias'])) {
            throw new InvalidArgumentException("Invalid mapping alias target for field \"{$field}\" in one or more indices.");
        }
        if ($conflict === null) {
            return $checked;
        }
        $ambiguous = match ($operator) {
            '=', '!=', '<>', 'match_phrase' => isset($conflict['type']),
            'like', 'not like' => $this->config['like_prefers_keyword_subfield'],
            default => false,
        };
        if ($ambiguous) {
            throw new InvalidArgumentException(sprintf(
                'Conflicting mappings for field "%s" across indices. Use a compatible field or an explicit operator such as term or match.',
                $field
            ));
        }
        return $checked;
    }

    /**
     * 递归扁平化 properties，生成 field => analyzer 映射
     */
    protected function flattenFieldMapping(string $prefix, array $props)
    {
        foreach ($props as $field => $meta) {
            $full = $prefix === '' ? $field : ($prefix . '.' . $field);

            if (!empty($meta['analyzer'])) {
                $this->fieldAnalyzers[$full] = $meta['analyzer'];
            }

            if (!empty($meta['fields']) && is_array($meta['fields'])) {
                foreach ($meta['fields'] as $subName => $subMeta) {
                    $subFull = $full . '.' . $subName;
                    if (!empty($subMeta['analyzer'])) {
                        $this->fieldAnalyzers[$subFull] = $subMeta['analyzer'];
                    }
                }
            }

            if (!empty($meta['properties']) && is_array($meta['properties'])) {
                $this->flattenFieldMapping($full, $meta['properties']);
            }
        }
    }

    /**
     * 根据字段名查 analyzer（支持 nested、multi-fields）
     */
    protected function getAnalyzerForField(string $field): ?string
    {
        $normalized = preg_replace('/\.keyword$/', '', $field);

        if (isset($this->fieldAnalyzers[$normalized])) {
            return $this->fieldAnalyzers[$normalized];
        }

        $parts = explode('.', $normalized);
        $n = count($parts);
        for ($i = 1; $i < $n; $i++) {
            $suffix = implode('.', array_slice($parts, $i));
            if (isset($this->fieldAnalyzers[$suffix])) {
                return $this->fieldAnalyzers[$suffix];
            }
        }
        $last = end($parts);
        return $this->fieldAnalyzers[$last] ?? null;
    }
}
