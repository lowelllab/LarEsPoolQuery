<?php

namespace Lowell\EsQueryBuilder;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Util\EsQueryString;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * 整合Elasticsearch查询构建器
 *
 * @package Lowell\EsQueryBuilder
 */
class EsQueryBuilderIntegrated
{

    /**
     * @author lowell-黄威
     * @email 13226431320@163.com
     * must（必须满足）、should（满足任一即可，加分项）、filter（过滤，不影响评分）、must_not（必须不满足）
     * DSL 使用了must 文档内必须满足must内所有条件，才会返回文档
     * DSL 使用了should 包含嵌套查询-表示除了must内的条件，可选在should中匹配
     *
     * 整合查询构建器
     */

    /**
     * @var EsClientInterface
     */
    protected $client;

    /**
     * 目标索引
     *
     * @var string
     */
    protected $index;

    /**
     * 存储 ES DSL 数组
     *
     * @var array
     */
    protected $dsl = [];

    /**
     * 字段过滤（对应 ES _source）
     *
     * @var array
     */
    protected $select = [];

    /**
     * 查询条件
     *
     * @var array
     */
    protected $wheres = [];

    /**
     * 排序条件
     *
     * @var array
     */
    protected $orders = [];

    /**
     * 偏移量
     *
     * @var int
     */
    protected $offset = 0;

    /**
     * 限制数量
     *
     * @var int
     */
    protected $limit = 0;

    /**
     * 聚合查询
     *
     * @var array
     */
    protected $aggregations = [];

    /**
     * 查询构建器配置
     *
     * @var array
     */
    protected $config;

    /**
     * 是否启用查询缓存
     *
     * @var bool
     */
    protected $useCache = false;

    /**
     * 缓存过期时间(秒)
     *
     * @var int
     */
    protected $cacheTTL = 300;

    /**
     * 数据版本号，用于缓存失效控制
     *
     * @var string
     */
    protected $version = '1.0';
    protected $health = null;

    /**
     * 索引级缓存版本号（进程内缓存，null 表示尚未读取）
     *
     * @var int|null
     */
    protected $indexCacheVersion = null;

    /**
     * 缓存策略类型
     *
     * @var string
     */
    protected $cacheStrategy = 'default';

    /**
     * 完整结果集缓存标识
     *
     * @var bool
     */
    protected $cacheFullResult = false;

    /**
     * 字段别名映射
     *
     * @var array
     */
    protected $fieldAliases = [];

    /**
     * 字段配置
     *
     * @var array
     */
    protected $fieldsConfig = [];

    private $fieldPrefix = '';

    /**
     * 用于 search_after 分页的排序值
     * @var array|null
     */
    protected $searchAfter = null;


    /**
     * @var array
     * 原始 mapping
     */
    protected $esFieldMapping = [];
    /**
     * @var array
     * 扁平化后的 field => analyzer
     */
    protected $fieldAnalyzers = [];

    /**
     * 节点偏好设置
     * 用于指定查询应该发送到哪个节点
     *
     * @var string
     */
    protected $preference = null;

    /**
     * 进程内 mapping 缓存：index => ['mappings'=>..., 'analyzers'=>...]
     *
     * @var array<string, array{mappings: array, analyzers: array}>
     */
    protected static $mappingCache = [];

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
        $this->config = array_merge([
            'log_queries' => config('elasticsearch.query_builder.log_queries',false),
            'throw_exceptions' => config('elasticsearch.query_builder.throw_exceptions',true),
            'cache_enabled' => config('elasticsearch.query_builder.cache_enabled', false),
            'cache_ttl' => config('elasticsearch.query_builder.cache_ttl', 300),
            'cache_prefix' => config('elasticsearch.query_builder.cache_prefix','es_query_'),
            'cache_strategy' => config('elasticsearch.query_builder.cache_strategy', 'default'),
            'cache_full_result_threshold' =>config('elasticsearch.query_builder.cache_full_result_threshold',1000), //当结果集预计小于此值时缓存完整结果
            'cache_retry_max' => config('elasticsearch.query_builder.cache_retry_max',3), //最大重试次数
            'cache_retry_delay' => config('elasticsearch.query_builder.cache_retry_delay',200000), //初始重试延迟（微秒）
            'lock_ttl_factor' => config('elasticsearch.query_builder.lock_ttl_factor',1.5), //锁TTL相对于缓存TTL的倍数
            'max_result_window' => config('elasticsearch.query_builder.max_result_window', 10000), //Elasticsearch默认最大结果窗口大小
            'skip_bootstrap' => config('elasticsearch.query_builder.skip_bootstrap', false), //测试/子查询时可跳过 info+mapping 往返
            'like_prefers_keyword_subfield' => config('elasticsearch.query_builder.like_prefers_keyword_subfield', true),
            'force_minimum_should_match' => config('elasticsearch.query_builder.force_minimum_should_match', true),
            'expected_version' => config('elasticsearch.query_builder.expected_version', null),
        ], $config);

        // 宿主可能直接传入 .env 字符串（"false" 是 truthy），统一归一为布尔
        $boolKeys = [
            'log_queries',
            'throw_exceptions',
            'cache_enabled',
            'skip_bootstrap',
            'force_minimum_should_match',
            'like_prefers_keyword_subfield',
        ];
        foreach ($boolKeys as $boolKey) {
            $this->config[$boolKey] = filter_var($this->config[$boolKey], FILTER_VALIDATE_BOOLEAN);
        }

        $this->useCache = $this->config['cache_enabled'];
        $this->cacheTTL = $this->config['cache_ttl'];
        $this->cacheStrategy = $this->config['cache_strategy'];
        $this->dsl['query'] = ['bool' => ['must' => [], 'should' => [], 'filter' => [], 'must_not' => []]];
        $this->loadFieldsConfig();
        if (empty($this->config['skip_bootstrap'])) {
            $this->checkESVersion();
            $this->bootstrapFieldMapping();
        }
    }

    /**
     * 加载并缓存 index mapping（进程内）。
     */
    protected function bootstrapFieldMapping(): void
    {
        if (isset(self::$mappingCache[$this->index])) {
            $this->esFieldMapping = self::$mappingCache[$this->index]['mappings'];
            $this->fieldAnalyzers = self::$mappingCache[$this->index]['analyzers'];
            return;
        }

        $this->loadFieldMapping($this->client->getMapping(['index' => $this->index]));
        self::$mappingCache[$this->index] = [
            'mappings' => $this->esFieldMapping,
            'analyzers' => $this->fieldAnalyzers,
        ];
    }

    /**
     * @param string|null $index null 时清空全部
     */
    public static function clearMappingCache(?string $index = null): void
    {
        if ($index === null) {
            self::$mappingCache = [];
            return;
        }
        unset(self::$mappingCache[$index]);
    }

    /**
     * 创建子查询构建器：继承 mapping，跳过 ES 往返。
     */
    protected function newSubBuilder(): self
    {
        $config = $this->config;
        $config['skip_bootstrap'] = true;
        $sub = new self($this->client, $this->index, $config);
        $sub->esFieldMapping = $this->esFieldMapping;
        $sub->fieldAnalyzers = $this->fieldAnalyzers;
        $sub->fieldsConfig = $this->fieldsConfig;
        $sub->useFieldPrefix($this->fieldPrefix);
        return $sub;
    }

    /**
     * 检查ES版本兼容性
     */
    protected function checkESVersion()
    {
        try {
            $versionResponse = $this->client->info();
            $esVersion = $versionResponse['version']['number'] ?? '';
            if (!empty($esVersion)) {
                $this->health = true;
                // 复用现有 info 响应。滚动升级期间允许相邻主版本暂时共存。
                $sdkMajor = EsClientFactory::sdkMajor($this->client);
                if ($sdkMajor !== null && preg_match('/^(\d+)\./', $esVersion, $matches)
                    && (int) $matches[1] !== $sdkMajor) {
                    Log::warning('Elasticsearch PHP client and server major versions differ', [
                        'client_major' => $sdkMajor,
                        'server_version' => $esVersion,
                    ]);
                }
            }
            $expected = $this->config['expected_version'] ?? null;
            if (!empty($expected) && !empty($esVersion) && version_compare($esVersion, (string) $expected, '!=')) {
                Log::warning('ES version mismatch', [
                    'expected' => $expected,
                    'actual' => $esVersion
                ]);
            }
        } catch (Throwable $e) {
            $this->health = false;
            Log::error('Failed to check ES version', ['exception' => $e]);
        }
    }
    public function checkESHealth()
    {
        try {
            $versionResponse = $this->client->info();
            $esVersion = $versionResponse['version']['number'];
            if(!empty($esVersion)){
                return true;
            }
            return false;
        } catch (Throwable $e) {
            Log::error('Failed to check ES Health', ['exception' => $e]);
            return false;
        }
    }
    public function getHealth()
    {
        return $this->health;
    }

    /**
     * 设置 search_after 分页的排序值
     * @param array $searchAfter
     * @return $this
     */
    public function searchAfter(array $searchAfter)
    {
        $this->searchAfter = $searchAfter;
        return $this;
    }

    /**
     * 清除 search_after 游标，使下次查询回到首页
     * @return $this
     */
    public function clearSearchAfter()
    {
        $this->searchAfter = null;
        return $this;
    }

    /**
     * @param string $prefix
     * @return $this
     * 使用查询前缀-闭包使用，暂时没有想到更好的办法，先这样用着
     */
    public function useFieldPrefix(string $prefix)
    {
        $this->fieldPrefix = $prefix;
        return $this;
    }

    /**
     * 加载字段配置
     */
    protected function loadFieldsConfig()
    {
        $this->fieldsConfig = config('es-fields.products', []);
    }

    public function getSort(): array
    {
        return $this->dsl['sort'] ?? [];
    }

    public function getLimit(): int
    {
        return (int) $this->limit;
    }

    /**
     * 切换到指定索引
     * @param string $index 索引名称
     * @return $this
     */
    public function switchIndex(string $index)
    {
        if ($index === $this->index) {
            return $this;
        }
        $this->index = $index;
        $this->indexCacheVersion = null;
        $this->reloadFieldMapping();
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
     * 索引/别名变更后重新加载 mapping，避免沿用上一个索引的字段类型与分析器
     */
    protected function reloadFieldMapping(): void
    {
        $this->esFieldMapping = [];
        $this->fieldAnalyzers = [];
        if (!empty($this->config['skip_bootstrap'])) {
            return;
        }
        try {
            $this->bootstrapFieldMapping();
        } catch (Throwable $e) {
            Log::error('Failed to reload mapping after index switch', [
                'index' => $this->index,
                'exception' => $e,
            ]);
        }
    }

    /**
     * 获取当前使用的索引名称
     * @return string
     */
    public function getCurrentIndex()
    {
        return $this->index;
    }

    /**
     * 模拟 Laravel select：指定返回字段（对应 ES _source），支持字段别名
     * 支持格式: field_name 或 field_name as alias_name
     */
    public function select(...$fields)
    {
        $this->select = [];
        $this->fieldAliases = [];

        $flattenedFields = Arr::flatten($fields);

        foreach ($flattenedFields as $field) {
            // 检查是否包含别名语法
            if (preg_match('/^(.*?)(?:\s+as\s+|\s+)(\S+)$/i', $field, $matches)) {
                $originalField = trim($matches[1]);
                $alias = trim($matches[2]);
                $this->select[] = $originalField;
                $this->fieldAliases[$originalField] = $alias;
            } else {
                $this->select[] = $field;
            }
        }

        return $this;
    }

    /**
     * 条件性添加查询约束（模拟 Laravel when 语法）
     * @param bool $condition 触发条件
     * @param \Closure $callback 条件为 true 时执行的回调（接收当前查询构建器实例）
     * @param \Closure|null $default 条件为 false 时执行的回调（可选）
     * @return $this
     */
    public function when(bool $condition, \Closure $callback, \Closure $default = null)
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
     * 模拟 Laravel where：支持等值、范围、模糊查询等，新增闭包支持（嵌套子查询）
     * @param string|\Closure $field 字段名或闭包（子查询）
     * @param mixed $operator 操作符（当$field为字符串时有效）
     * @param mixed $value 值（当$field为字符串时有效）
     * @param string $boolean 逻辑类型（must/should/must_not/filter）
     * @return $this
     */
    public function where($field, $operator = null, $value = null, $boolean = 'must')
    {
        $this->assertBooleanClause($boolean);

        // 处理闭包参数：闭包表示嵌套子查询
        if ($field instanceof \Closure) {
            $subBuilder = $this->newSubBuilder();

            //执行闭包，向子查询添加条件
            $field($subBuilder);

            //提取子查询的 bool 条件
            $subBool = $subBuilder->dsl['query']['bool'] ?? [];

            //过滤空条件（避免无效查询）
            $hasConditions = false;
            foreach ($subBool as $type => $conditions) {
                if (!empty($conditions)) {
                    $hasConditions = true;
                    break;
                }
            }
            if (!$hasConditions) {
                Log::warning('Closure in where() contains no valid conditions');
                return $this;
            }

            $this->assertShouldSemanticsAreExplicit($subBool, 'where() closure');

            //将子查询作为嵌套 bool 查询添加到主查询
            $this->dsl['query']['bool'][$boolean][] = ['bool' => $subBool];
            return $this;
        }

        // 原有逻辑：处理字符串字段的条件（保持不变）
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        // 特殊处理 dis_max 操作符（该分支绕过 buildWhereCondition，校验须就地做）
        if ($operator === 'dis_max') {
            if (!is_array($value)) {
                throw new InvalidArgumentException(
                    sprintf('dis_max on field "%s" requires an array of query options.', $field)
                );
            }
            $this->dsl['query']['bool'][$boolean][] = ['dis_max' => $value];
            return $this;
        }

        $condition = $this->buildWhereCondition($field, $operator, $value);

        if ($condition) {
            $this->dsl['query']['bool'][$boolean][] = $condition;
        } else {
            Log::warning('Invalid where condition', [
                'field' => $field,
                'operator' => $operator,
                'value' => $value
            ]);
        }

        return $this;
    }

    public function orWhere($field, $operator = null, $value = null)
    {
        // 闭包参数：嵌套子查询
        if ($field instanceof \Closure) {
            $subBuilder = $this->newSubBuilder();

            $field($subBuilder);

            //直接读取子查询的 bool 部分
            $subBool = $subBuilder->dsl['query']['bool'] ?? [];

            //检查是否有条件
            $hasConditions = false;
            foreach ($subBool as $type => $conditions) {
                if (!empty($conditions)) {
                    $hasConditions = true;
                    break;
                }
            }
            if (!$hasConditions) {
                Log::warning('Closure in orWhere() contains no valid conditions');
                return $this;
            }

            $this->assertShouldSemanticsAreExplicit($subBool, 'orWhere() closure');

            // 把子 bool 查询挂到 should
            $this->dsl['query']['bool']['should'][] = ['bool' => $subBool];
            return $this;
        }
        // 两参数形式：orWhere('status', 'active') => operator '='
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        // 非闭包：走普通字段逻辑，但强制 should
        return $this->where($field, $operator, $value, 'should');
    }

    /**
     * whereIn 条件查询
     */
    public function whereIn(string $field, array $values,$boolean = 'must')
    {
        return $this->where($field, 'in', $values,$boolean);
    }

    /**
     * whereNotIn 条件查询
     */
    public function whereNotIn(string $field, array $values,$boolean = 'must')
    {
        return $this->where($field, 'not in', $values,$boolean);
    }

    /**
     * whereNull 条件查询（字段不存在）
     * 默认写入 must 子句中的「must_not exists」结构；也可挂到 should/filter/must_not。
     */
    public function whereNull(string $field, string $boolean = 'must')
    {
        $this->assertBooleanClause($boolean);
        $field = $this->qualifyField($field);
        $clause = ['bool' => ['must_not' => [['exists' => ['field' => $field]]]]];
        if ($boolean === 'must_not') {
            // 否定「不存在」≈ 必须存在
            $this->dsl['query']['bool']['must'][] = ['exists' => ['field' => $field]];
            return $this;
        }
        $this->dsl['query']['bool'][$boolean][] = $clause;
        return $this;
    }

    /**
     * orWhereNull — should 语义下的空值条件
     */
    public function orWhereNull(string $field)
    {
        return $this->whereNull($field, 'should');
    }

    /**
     * whereNotNull 条件查询
     */
    public function whereNotNull(string $field, string $boolean = 'must')
    {
        $this->assertBooleanClause($boolean);
        $this->dsl['query']['bool'][$boolean][] = ['exists' => ['field' => $this->qualifyField($field)]];
        return $this;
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
        $subfield = $queryRule['keyword_subfield'] ?? null;
        return is_string($subfield) && $subfield !== '' ? $subfield : $field;
    }

    /**
     * 应用 nested 闭包的字段前缀（whereNested 时子构建器持有 path 前缀）
     */
    protected function qualifyField(string $field): string
    {
        if (empty($this->fieldPrefix)) {
            return $field;
        }
        if (str_starts_with($field, $this->fieldPrefix . '.')) {
            return $field;
        }
        return $this->fieldPrefix . '.' . $field;
    }

    /**
     * whereBetween 条件查询
     */
    public function whereBetween(string $field, array $values)
    {
        return $this->where($field, 'between', $values);
    }

    /**
     * whereNotBetween 条件查询
     */
    public function whereNotBetween(string $field, array $values)
    {
        return $this->where($field, 'not between', $values);
    }

    /**
     * 获取字段的原始映射配置（支持嵌套字段）
     *
     * @param string $field
     * @return array
     */
    protected function getFieldMapping(string $field): array
    {
        $fieldParts = explode('.', $field);
        $currentMapping = $this->esFieldMapping;
        foreach ($fieldParts as $part) {
            if (isset($currentMapping['properties'][$part])) {
                $currentMapping = $currentMapping['properties'][$part];
            } elseif (isset($currentMapping['fields'][$part])) {
                // multi-fields 子字段，如 uniqid.keyword
                $currentMapping = $currentMapping['fields'][$part];
            } else {
                Log::warning('Field not found in ES mapping', ['field' => $field]);
                return [];
            }
        }

        return $currentMapping;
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
        $fieldType = $fieldMapping['type'] ?? 'text'; //默认按文本处理

        //基础规则初始化
        $rule = [
            'field' => $field,
            'type' => $fieldType,
            'supports' => [],
            'default_operator' => 'term', //默认操作符
        ];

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
                //解析所有子字段（multi-fields）
                $subfields = $this->parseSubfields($field, $fieldMapping);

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
                Log::warning('Unknown field type in mapping', [
                    'field' => $field,
                    'type' => $fieldType
                ]);
        }
        return $rule;
    }


    /**
     * must/filter 与 should 共存、且没有显式 minimum_should_match 时，ES 把 msm 默认成 0：
     * should 只影响打分，完全不参与过滤。从 Laravel 迁过来的 `where()->orWhere()` 正好落进
     * 这个陷阱，表现为静默少返回数据（`status=1 OR group=A` 退化成只有 `status=1`）。
     *
     * 想要 OR 语义：把 orWhere 放进独立闭包 `->where(fn($q) => $q->orWhere(..)->orWhere(..))`。
     * 想让 should 只做打分加权：显式 `minimumShouldMatch(0)` 表态。
     *
     * @throws InvalidArgumentException
     */
    protected function assertShouldSemanticsAreExplicit(array $bool, string $context): void
    {
        if (empty($bool['should']) || array_key_exists('minimum_should_match', $bool)) {
            return;
        }
        // must_not 不影响 ES 的 msm 默认值，只有 must / filter 会把它压成 0
        if (empty($bool['must']) && empty($bool['filter'])) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Ambiguous should clause in %s: must/filter and should coexist without minimum_should_match, '
            . 'so the should clause only affects scoring and is silently ignored as a filter. '
            . 'For OR semantics, group the orWhere() calls in their own closure: '
            . '->where(function ($q) { $q->orWhere(...)->orWhere(...); }). '
            . 'To keep should as a scoring boost only, call minimumShouldMatch(0) explicitly.',
            $context
        ));
    }

    /**
     * bool 子句只有四种；拼错会直接生成 ES 无法解析的 DSL。
     *
     * @throws InvalidArgumentException
     */
    protected function assertBooleanClause(string $boolean): void
    {
        static $allowed = ['must', 'should', 'filter', 'must_not'];

        if (!in_array($boolean, $allowed, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown bool clause "%s"; expected one of %s.',
                $boolean,
                implode(' / ', $allowed)
            ));
        }
    }

    /**
     * 拦下会生成非法 DSL 的列表值。
     *
     * 只有 in / not in / between 这类操作符接受列表；其余操作符收到 [a, b] 会拼出
     * {"match":{"f":["a","b"]}} 这类 ES 直接拒绝的查询。这里提前抛出，而不是丢弃条件——
     * 静默丢条件会放宽结果集，比报错更危险。
     *
     * @param mixed $value
     * @throws InvalidArgumentException
     */
    protected function guardListValue(string $field, string $operator, $value, array $queryRule): void
    {
        if (!is_array($value) || !array_is_list($value)) {
            return;
        }

        if (in_array($operator, ['in', 'not in', 'between', 'not between'], true)) {
            return;
        }

        // date 等 range 型字段的 '=' 支持 [gte, lte] 两元组
        if ($operator === '=' && ($queryRule['default_operator'] ?? null) === 'range' && count($value) === 2) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Operator "%s" on field "%s" does not accept a list value; use whereIn()/whereBetween(), '
            . 'or pass an associative options array such as ["query" => ..., "operator" => ...].',
            $operator,
            $field
        ));
    }

    /**
     * where条件构建
     * 目前全部用match,term 精确匹配，用于分词，
     * 可以读取配置es-fields.php动态读取type类匹配使用规则
     * - 精确匹配（term）
     * - 范围查询（range）
     * - 通配符查询（wildcard）
     * - 存在性查询（exists）
     * - 多值匹配（terms）
     * 其他规则以此类推
     */
    protected function buildWhereCondition($field, $operator, $value)
    {
        //添加字段前缀
        $field = $this->qualifyField($field);
        //获取字段查询规则
        $queryRule = $this->getQueryRuleByFieldType($field);
        $fieldType = $this->fieldsConfig[$field]['type'] ?? null;
        $operator = strtolower((string) $operator);
        $this->guardListValue($field, $operator, $value, $queryRule);
        switch ($operator) {
            case '=':
                //根据字段类型选择合适的查询操作符
                if ($queryRule['default_operator'] === 'term') {
                    return ['term' => [$field => $value]];
                } elseif ($queryRule['default_operator'] === 'match') {
                    return ['match' => [$field => $value]];
                } elseif ($queryRule['default_operator'] === 'range' && is_array($value) && count($value) === 2) {
                    return ['range' => [$field => ['gte' => $value[0], 'lte' => $value[1]]]];
                }
                //默认使用term查询
                return ['term' => [$field => $value]];
            case '!=':
            case '<>':
                return ['bool' => ['must_not' => ['term' => [$field => $value]]]];
            case '>':
                return ['range' => [$field => ['gt' => $value]]];
            case '<':
                return ['range' => [$field => ['lt' => $value]]];
            case '>=':
                return ['range' => [$field => ['gte' => $value]]];
            case '<=':
                return ['range' => [$field => ['lte' => $value]]];
            case 'like':
                //通配符查询：先转义用户 * ? \，再把 SQL %/_ 转为通配符
                $value = EsQueryString::escapeWildcard(trim((string) $value), true);
                //analyzed text 上的 wildcard 几乎不会命中整词，改打 keyword 子字段
                return ['wildcard' => [$this->wildcardTargetField($field, $queryRule) => $value]];
            case 'not like':
                $value = EsQueryString::escapeWildcard(trim((string) $value), true);
                //必须与 like 打在同一字段上，否则 not like 排除不掉 like 能命中的文档
                return ['bool' => ['must_not' => ['wildcard' => [$this->wildcardTargetField($field, $queryRule) => $value]]]];
            case 'in':
                $values = is_array($value) ? $value : iterator_to_array($value);
                return ['terms' => [$field => $values]];
            case 'not in':
                $values = is_array($value) ? $value : iterator_to_array($value);
                return ['bool' => ['must_not' => ['terms' => [$field => $values]]]];
            case 'between':
                if (!is_array($value) || count($value) !== 2) {
                    throw new InvalidArgumentException(
                        sprintf('between on field "%s" requires exactly two values [min, max].', $field)
                    );
                }
                return ['range' => [$field => ['gte' => $value[0], 'lte' => $value[1]]]];
            case 'not between':
                if (!is_array($value) || count($value) !== 2) {
                    throw new InvalidArgumentException(
                        sprintf('not between on field "%s" requires exactly two values [min, max].', $field)
                    );
                }
                return ['bool' => ['must_not' => ['range' => [$field => ['gte' => $value[0], 'lte' => $value[1]]]]]];
            case 'term':
                return ['term' => [$field => $value]];
            case 'match':
                //对于text类型，可以指定分析器
                if (is_array($value)) {
                    //支持数组形式的参数，如 ['query' => '广州公园', 'operator' => 'and']
                    return ['match' => [$field => $value]];
                } elseif ($queryRule['default_operator'] === 'match' && isset($queryRule['analyzer'])) {
                    return ['match' => [$field => ['query' => $value, 'analyzer' => $queryRule['analyzer']]]];
                }
                return ['match' => [$field => $value]];
            case 'match_phrase':
                //仅对text类型支持match_phrase
                if (in_array('match_phrase', $queryRule['supports'] ?? [])) {
                    if (is_array($value)) {
                        //支持数组形式的参数，如 ['query' => 'quick brown', 'slop' => 1]
                        return ['match_phrase' => [$field => $value]];
                    }
                    return ['match_phrase' => [$field => $value]];
                }
                throw new InvalidArgumentException(sprintf(
                    'Operator "match_phrase" is not supported for field "%s" (mapping type: %s).',
                    $field,
                    $queryRule['type'] ?? $fieldType ?? 'unknown'
                ));
            case 'dis_max':
                //支持 dis_max 查询
                if (is_array($value)) {
                    return ['dis_max' => $value];
                }
                throw new InvalidArgumentException(
                    sprintf('dis_max on field "%s" requires an array of query options.', $field)
                );
            case 'query_string':
                //支持 query_string 查询；数组形态由调用方（whereQueryString）自行决定是否转义
                if (is_array($value)) {
                    return ['query_string' => $value];
                }
                //标量形态默认转义保留字符，避免用户输入被当作 Lucene 语法
                return ['query_string' => [
                    'query' => EsQueryString::escapeQueryString((string) $value),
                    'fields' => [$field],
                ]];
            case 'multi_match':
                //支持 multi_match 查询
                if (is_array($value)) {
                    return ['multi_match' => $value];
                }
                return ['multi_match' => ['query' => $value, 'fields' => [$field]]];
            case 'prefix':
                if (is_array($value)) {
                    //支持数组形式的参数，如 ['value' => '熊猫', 'boost' => 3.0]
                    return ['prefix' => [$field => $value]];
                }
                return ['prefix' => [$field => $value]];
            default:
                // 静默丢弃条件会让过滤失效、结果集放大，必须在构建期就失败
                throw new InvalidArgumentException(
                    sprintf('Unsupported operator "%s" on field "%s".', $operator, $field)
                );
        }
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
     * 跳过指定数量的记录
     */
    public function skip(int $value)
    {
        $this->offset = $value;
        return $this;
    }

    /**
     * 获取指定数量的记录
     */
    public function take(int $value)
    {
        $this->limit = $value;
        return $this;
    }

    /**
     * @param int $perPage
     * @return LengthAwarePaginator
     * 分页方法
     */
    public function autoPaginate(int $perPage = 15)
    {
        $requestedPerPage = request()->input('pageSize', $perPage);
        $page = request()->page ?? 1;
        $lastSort = request()->input('last_sort');
        $total = $this->count();

        //如果提供了last_sort参数，无论数据量大小，都使用search_after分页
        if (!empty($lastSort)) {
            return $this->paginate($requestedPerPage);
        }

        //小数据量或浅分页：使用from/size
        if ($total <= 10000 && $page <= 10) {
            return $this->paginate($requestedPerPage);
        }

        //中等数据量、用户交互分页：需要last_sort参数
        if ($total <= 200000) {
            Log::warning('Missing last_sort parameter for deep pagination', [
                'page' => $page,
                'total' => $total
            ]);
            // 返回第一页数据并包含last_sort
            return $this->paginate($requestedPerPage);
        }

        //超大数据量、批量操作：使用scroll
        return $this->scrollPaginate($requestedPerPage);
    }


    /**
     * 生成分页查询的缓存键
     * @param int $page 页码
     * @param int $perPage 每页数量
     * @return string
     * paginate该方法给到page分页缓存使用
     *
     */
    protected function getPaginateCacheKey(int $page, int $perPage): string
    {
        $cacheParams = [
            'index' => $this->index,
            'dsl' => $this->dsl,
            'page' => $page,
            'per_page' => $perPage,
            'search_after' => $this->searchAfter,
            'version' => $this->version,
            'select' => $this->select,
        ];
        return $this->config['cache_prefix'] . md5(json_encode($cacheParams));
    }

    /**
     * 模拟 Laravel paginate：处理 ES from/size 分页和 search_after 分页，返回 Laravel 分页对象
     * last_sort的值必须是JSON 格式的数组字符串，与orderBy定义的字段顺序完全一致。
     * 其值来源于上一页返回结果中最后一条记录的sort字段（可通过$record['sort']获取）。
     * 类型需匹配排序字段类型（日期为字符串、数字为数值、_id为字符串），否则会导致分页错误
     * @example
     * /api/products?page=2&last_sort=["时间","100001"]
     */
    public function paginate(int $perPage = 15, $page = null, $columns = ['*'])
    {
        try {
            //获取请求的页码、每页数量和上一页最后一条记录的排序值
            $page = $page !== null ? (int)$page : (int)request()->input('page', 1);
            $lastSort = request()->input('last_sort');

            //$pageSize = request()->input('pageSize');
            //确定每页记录数
            //if (!empty($pageSize) && is_numeric($pageSize) && $pageSize > 0) {
            //    $perPage = (int)$pageSize;
            //}

            $page = max(1, $page);
            //处理字段选择
            if ($columns !== ['*']) {
                $this->select($columns);
            }
            //处理 search_after 分页
            if (!empty($lastSort)) {
                $searchAfterValue = is_array($lastSort) ? $lastSort : json_decode($lastSort, true);
                if (is_array($searchAfterValue)) {
                    $this->searchAfter($searchAfterValue);
                } else {
                    Log::warning('Invalid last_sort value', ['last_sort' => $lastSort]);
                }
            }
            //如果启用缓存，先检查缓存
            $cacheKey = null;
            $cachedResult = null;
            if ($this->useCache) {
                $cacheKey = $this->getPaginateCacheKey($page, $perPage);
                $cachedResult = Cache::get($cacheKey);
            }
            //如果缓存命中，直接使用缓存结果
            if ($this->useCache && $cachedResult) {
                if ($this->config['log_queries']) {
                    $this->dslLogger()->debug('Cached result--命中缓存！', ['key' => $cacheKey]);
                }
                return $cachedResult;
            }
            //缓存未命中，执行正常查询流程
            $this->take($perPage); // 显性设置limit对应ES size

            //构建计数参数（获取总记录数）
            $countParams = $this->buildParams(true);
            unset($countParams['_source']);
            if(isset($countParams['body']['sort'])){
                unset($countParams['body']['sort']);
            }
            $isCollapse = false;//是否聚合
            if(isset($countParams['body']['aggs'])){
                $isCollapse = true;//是否聚合
            }
            $countStart = microtime(true);
            //获取总记录数
            if(!$isCollapse){
                $countResponse = $this->client->count($countParams);
            $total = $countResponse['count'] ?? 0;
        }else{
            //带聚合查询需要获取分页的场景
            //gangHan:聚合查询的话,count不支持aggs,目前快速落地想到的初步方案是使用search的size=0,然后获取aggs的bucket数量
            $countResponse = $this->client->search($countParams);
            $total = $countResponse['aggregations']['total']['value'] ?? $countResponse['hits']['total']['value']??0;
            $countTime = round(microtime(true) - $countStart, 2) . 's';//执行获取分页总数的时间
            $this->dslLogger()->info('es聚合分页查询总数时间：'.$countTime);
        }
        $countTime = round(microtime(true) - $countStart, 2) . 's';//执行获取分页总数的时间

        //获取配置的最大结果窗口大小
        $maxResultWindow = $this->config['max_result_window'];

        //检查并调整每页数量：如果每页数量超过最大结果窗口，使用最大结果窗口大小
        if ($perPage > $maxResultWindow) {
            Log::warning('perPage exceeds max_result_window, clamped', [
                'index' => $this->index,
                'per_page' => $perPage,
                'max_result_window' => $maxResultWindow,
            ]);
            $perPage = $maxResultWindow;
            //当每页数量被调整时，重置页码为1
            $page = 1;
        }

        //超出 max_result_window 的深分页 ES 无法服务，不能静默改回第 1 页
        $calculatedWindow = ($page - 1) * $perPage + $perPage;
        if ($calculatedWindow > $maxResultWindow) {
            $message = sprintf(
                'Requested page %d exceeds max_result_window (%d); use search_after for deep pagination.',
                $page,
                $maxResultWindow
            );
            if ($this->config['throw_exceptions']) {
                throw new RuntimeException($message, 500);
            }
            Log::warning($message, ['index' => $this->index, 'per_page' => $perPage]);
            $page = max(1, (int) floor($maxResultWindow / $perPage));
        }

        // 越界页码不钳制：与 Laravel paginate() 一致返回空集并如实上报 currentPage，
        // 钳制到最后一页会让客户端的无限滚动永远翻不到底。

            //构建查询参数
            $params = $this->buildParams();
            $params['size'] = $perPage;

            //不使用search_after时计算偏移量
            if (empty($this->searchAfter)) {
                $params['from'] = ($page - 1) * $perPage;
            }

            //记录查询日志
            $this->logQuery($params);

            //执行查询
            $response = $this->client->search($params);
            $items = $this->processResults($response);
            //准备分页链接参数
            $queryParams = request()->query();
            unset($queryParams['page']);

            //当前页最后一条记录的排序值，供下一页 search_after 定位
            $lastSortValue = $this->getLastSortValue($items);
            if ($lastSortValue) {
                $queryParams['last_sort'] = json_encode($lastSortValue);
            }

            //创建分页器
            $paginator = new LengthAwarePaginator(
                $items,
                $total,
                $perPage,
                $page,
                [
                    'path' => request()->url(),
                    'query' => $queryParams
                ]
            );
            if ($lastSortValue) {
                $paginator->appends('last_sort', json_encode($lastSortValue));
                $paginator->last_sort = $lastSortValue;
            }
            //缓存结果（如果启用缓存）
            if ($this->useCache) {
                //根据策略决定是否缓存完整结果
                if ($this->cacheFullResult || $perPage <= $this->config['cache_full_result_threshold']) {
                    Cache::put($cacheKey, $paginator, $this->cacheTTL);
                }
            }

            return $paginator;
        } catch (InvalidArgumentException $e) {
            // 调用方写错了查询，不属于「ES 不可达」的降级范围；吞掉等于又回到静默出错
            throw $e;
        } catch (Throwable $e) {
            // 异常处理保持不变
            $errorMsg = "ES Paginate failed: {$e->getMessage()}";
            Log::error($errorMsg, [
                'exception' => $e,
                'index' => $this->index,
                'page' => $page ?? 1,
                'per_page' => $perPage
            ]);

            if ($this->config['throw_exceptions']) {
                throw new RuntimeException($errorMsg, 500, $e);
            }

            return new LengthAwarePaginator([], 0, $perPage);
        }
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
     * 根据ID查找记录
     */
    public function find($id, $columns = ['*'])
    {
        try {
            $params = [
                'index' => $this->index,
                'id' => $id
            ];

            if ($columns !== ['*']) {
                // find($id, ['a','b']) 与 find($id, 'a', 'b') 都只取字段名，不能把 $id 混进 _source
                $params['_source'] = is_array($columns)
                    ? $columns
                    : array_slice(func_get_args(), 1);
            }

            $response = $this->client->get($params);
            return collect($response['_source'])->merge(['_id' => $response['_id']]);
        } catch (Throwable $e) {
            Log::error('ES Find failed', ['exception' => $e, 'id' => $id]);
            return null;
        }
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
     * 设置是否使用缓存
     */
    public function withCache(bool $useCache = true)
    {
        $this->useCache = $useCache;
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

    public function getLastSortValue(Collection $page)
    {
        $lastRecord = $page->last();
        if (!is_array($lastRecord)) {
            return null;
        }
        return $lastRecord['_sort'] ?? $lastRecord['sort'] ?? null;
    }

    /**
     * 构建查询参数
     */
    protected function buildParams(bool $count = false)
    {
        $this->assertShouldSemanticsAreExplicit($this->dsl['query']['bool'] ?? [], 'query');

        $params = [
            'index' => $this->index,
            'body' => $this->normalizeMinimumShouldMatch($this->dsl),
        ];

        // 字段过滤（_source）
        if (!empty($this->select)) {
            $params['_source'] = $this->select;
        }
        // 处理分页
        if (!$count) {
            if (!empty($this->searchAfter) && $this->limit <= 0) {
                throw new InvalidArgumentException('search_after requires take()/size > 0');
            }
            if ($this->limit > 0) {
                $params['size'] = $this->limit;
                if (!empty($this->searchAfter)) {
                    $params['body']['search_after'] = $this->searchAfter;
                    unset($params['from']);
                } else {
                    $params['from'] = $this->offset;
                }
            }
        }

        // 处理聚合
        if (!empty($this->aggregations)) {
            $params['body']['aggs'] = $this->aggregations;
        } else {
            if ($count && isset($params['body']['collapse'])) {
                if (!empty($params['body']['collapse']['field'])) {
                    $params['body']['aggs'] = $this->returnSearchAggrCount($params['body']['collapse']['field']);
                    $params['body']['size'] = 0;
                }
                unset($params['body']['collapse']);
            }
        }
        // 添加节点偏好设置
        if (isset($this->preference)) {
            $params['preference'] = $this->preference;
        }

        if (!empty($this->config['log_queries'])) {
            $this->dslLogger()->debug('Built ES params', ['params' => json_encode($params, JSON_UNESCAPED_UNICODE)]);
        }
        return $params;
    }

    /**
     * DSL 调试日志通道：宿主未配置 esdsl 通道时回退默认通道，日志本身不得影响查询。
     */
    protected function dslLogger(): LoggerInterface
    {
        try {
            if (config('logging.channels.esdsl')) {
                return Log::channel('esdsl');
            }
            return Log::getFacadeRoot();
        } catch (Throwable $e) {
            return new NullLogger();
        }
    }

    /**
     * 仅 should 且 msm 缺失/为 0 时强制为 1，避免匹配全库。
     *
     * 纯函数：不修改 $this->dsl，否则同一构建器复用时缓存键会漂移。
     */
    protected function normalizeMinimumShouldMatch(array $dsl): array
    {
        if (empty($this->config['force_minimum_should_match'])) {
            return $dsl;
        }
        $bool = $dsl['query']['bool'] ?? null;
        if (!is_array($bool)) {
            return $dsl;
        }
        $hasShould = !empty($bool['should']);
        $hasMust = !empty($bool['must']);
        $hasFilter = !empty($bool['filter']);
        $hasMustNot = !empty($bool['must_not']);
        if (!$hasShould || $hasMust || $hasFilter || $hasMustNot) {
            return $dsl;
        }
        $msm = $bool['minimum_should_match'] ?? null;
        if ($msm === null || $msm === 0 || $msm === '0') {
            $dsl['query']['bool']['minimum_should_match'] = 1;
        }
        return $dsl;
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
     * 处理查询结果
     */
    protected function processResults(array $response)
    {
        return collect($response['hits']['hits'] ?? [])->map(function ($hit) {
            // 关闭 _source 或只取 script_fields 时 hit 可能没有 _source
            $source = $hit['_source'] ?? [];

            // 应用字段别名
            if (!empty($this->fieldAliases)) {
                $aliasedSource = [];

                foreach ($source as $field => $value) {
                    if (isset($this->fieldAliases[$field])) {
                        $aliasedSource[$this->fieldAliases[$field]] = $value;
                    } else {
                        $aliasedSource[$field] = $value;
                    }
                }
                $source = $aliasedSource;
            }
            // 显式赋值：_source 中的同名字段不得遮蔽 ES 元数据（尤其 sort，会破坏 search_after）
            $source['_id'] = $hit['_id'];
            $source['_sort'] = $hit['sort'] ?? null;
            if (!array_key_exists('sort', $source)) {
                $source['sort'] = $hit['sort'] ?? null;
            }
            return $source;
        });
    }
    /**
     * 执行查询并处理缓存（优化后）
     * @return Collection
     */
    public function get($columns = ['*'])
    {
        if ($columns !== ['*']) {
            $this->select($columns);
        }
        //未启用缓存时直接查询
        if (!$this->useCache) {
            $response = $this->client->search($this->buildParams());
            return $this->processResults($response);
        }

        //生成唯一缓存键（包含所有影响结果的参数）
        $cacheKey = $this->generateCacheKey();
        $fullKey = $this->generateFullResultCacheKey();
        $lockKey = "lock:{$cacheKey}";

        // 缓存命中：page key → full key
        if (Cache::has($cacheKey)) {
            $result = Cache::get($cacheKey);
            if ($this->config['log_queries']) {
                $this->dslLogger()->debug('ES cache hit', ['key' => $cacheKey, 'index' => $this->index]);
            }
            return $result;
        }
        if (Cache::has($fullKey)) {
            $fullResult = Cache::get($fullKey);
            if ($fullResult instanceof Collection) {
                if ($this->config['log_queries']) {
                    $this->dslLogger()->debug('ES full cache hit', ['key' => $fullKey, 'index' => $this->index]);
                }
                return $this->applyPaginationToCachedResult($fullResult);
            }
        }

        // 缓存未命中：尝试获取锁
        $lockTtl = $this->determineLockTTL(); // 动态计算锁过期时间
        if (Cache::add($lockKey, 1, $lockTtl)) {
            try {
                // 抢到锁：执行ES查询
                $response = $this->client->search($this->buildParams());
                $result = $this->processResults($response);

                // 计算缓存时长（基于策略）
                $ttl = $this->determineCacheTTL();

                // 缓存空结果（短TTL）
                if ($result->isEmpty()) {
                    $ttl = min($ttl, 60); // 空结果缓存1分钟
                }

                // 只有本次响应确实覆盖了整个结果集时才写 full key，否则后续按 offset 切片会缺行
                if ($this->shouldCacheFullResult() && $this->responseIsCompleteResult($response, $result)) {
                    Cache::put($fullKey, $result, $ttl);
                } else {
                    Cache::put($cacheKey, $result, $ttl);
                }

                if ($this->config['log_queries']) {
                    $this->dslLogger()->debug('ES cache updated', ['key' => $cacheKey, 'ttl' => $ttl]);
                }
                return $result;
            } catch (Throwable $e) {
                Log::error('ES query failed while holding lock', [
                    'exception' => $e,
                    'key' => $cacheKey
                ]);
                throw $e; // 抛异常由上层处理
            } finally {
                // 无论成功失败，强制释放锁
                Cache::forget($lockKey);
            }
        }

        // 未抢到锁：重试获取缓存（指数退避），耗尽后回源
        return $this->retryGetCache($cacheKey, $fullKey);
    }

    /**
     * 判断本次响应是否为完整结果集（可安全写入 full key 供其它分页切片）
     */
    protected function responseIsCompleteResult(array $response, Collection $result): bool
    {
        if ($this->offset > 0 || !empty($this->searchAfter)) {
            return false;
        }

        $total = $response['hits']['total']['value'] ?? $response['hits']['total'] ?? null;
        if ($total === null) {
            return false;
        }

        return $result->count() >= (int) $total;
    }

    /**
     * 生成唯一缓存键（确保不同查询的键唯一）
     * @return string
     */
    protected function generateCacheKey()
    {
        $keyData = [
            'index' => $this->index,
            'index_cache_version' => $this->indexCacheVersion(), // clearIndexCache 通过递增此值整体失效
            'version' => $this->version, // 用于缓存失效控制
            'dsl' => $this->dsl, // 包含查询条件、排序等
            'offset' => $this->offset,
            'limit' => $this->limit,
            'search_after' => $this->searchAfter, // 分页参数
            'select' => $this->select, // 字段过滤
        ];
        return $this->config['cache_prefix'] . md5(json_encode($keyData));
    }

    /**
     * 索引级缓存版本号：clearIndexCache() 递增后，该索引的所有缓存键随之改变
     */
    protected function indexCacheVersion(): int
    {
        if ($this->indexCacheVersion !== null) {
            return $this->indexCacheVersion;
        }
        try {
            $this->indexCacheVersion = (int) (Cache::get(self::indexCacheVersionKey($this->index)) ?? 0);
        } catch (Throwable $e) {
            $this->indexCacheVersion = 0;
        }
        return $this->indexCacheVersion;
    }

    protected static function indexCacheVersionKey(string $index): string
    {
        return 'es_index_cache_version:' . $index;
    }

    /**
     * 生成完整结果集缓存键
     * @return string
     */
    protected function generateFullResultCacheKey()
    {
        // 移除分页参数，确保同一查询的完整结果共用一个键
        $keyData = [
            'index' => $this->index,
            'index_cache_version' => $this->indexCacheVersion(),
            'version' => $this->version,
            'dsl' => $this->dsl,
            'select' => $this->select,
            'full_result' => true, // 标记为完整结果
        ];
        return $this->config['cache_prefix'] . 'full:' . md5(json_encode($keyData));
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
     * 指数退避重试获取缓存
     * @param string $cacheKey
     * @return Collection
     */
    protected function retryGetCache(string $cacheKey, ?string $fullKey = null)
    {
        $maxRetries = $this->config['cache_retry_max'] ?? 3; // 最大重试次数（从配置读取）
        $initialDelay = $this->config['cache_retry_delay'] ?? 200000; // 初始延迟200ms
        $retries = 0;
        $delay = $initialDelay;

        while ($retries < $maxRetries) {
            usleep($delay);
            $result = Cache::get($cacheKey);
            if ($result !== null) {
                $this->dslLogger()->debug('ES cache hit after retry', [
                    'key' => $cacheKey,
                    'retries' => $retries + 1
                ]);
                return $result;
            }
            // 锁持有者可能只写了完整结果集键，读取顺序需与 get() 保持一致
            if ($fullKey !== null) {
                $fullResult = Cache::get($fullKey);
                if ($fullResult instanceof Collection) {
                    $this->dslLogger()->debug('ES full cache hit after retry', [
                        'key' => $fullKey,
                        'retries' => $retries + 1
                    ]);
                    return $this->applyPaginationToCachedResult($fullResult);
                }
            }
            $retries++;
            $delay *= 2; // 指数退避（200ms → 400ms → 800ms）
            $this->dslLogger()->debug('ES cache retry', [
                'key' => $cacheKey,
                'retries' => $retries,
                'next_delay' => $delay / 1000000 . 's'
            ]);
        }

        // 重试耗尽：回源查询，禁止返回空集合冒充无数据
        Log::warning('ES cache retry exhausted, falling back to ES', ['key' => $cacheKey]);
        $response = $this->client->search($this->buildParams());
        $result = $this->processResults($response);
        $ttl = min($this->determineCacheTTL(), 60);
        Cache::put($cacheKey, $result, $ttl);
        return $result;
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
     * 获取第一条记录
     */
    public function first($columns = ['*'])
    {
        $this->take(1);
        $results = $this->get($columns);
        return $results->first();
    }

    /**
     * 获取记录总数
     */
    public function count($column = '*')
    {
        try {
            if ($column === '*') {
                $hasCollapse = isset($this->dsl['collapse']['field']);
                $params = $this->buildParams(true);
                unset($params['_source']);
                if (isset($params['body']['sort'])) {
                    unset($params['body']['sort']);
                }
                // collapse 场景：_count 不支持 aggs，改用 search size=0 + cardinality
                if ($hasCollapse || isset($params['body']['aggs'])) {
                    $params['size'] = 0;
                    $response = $this->client->search($params);
                    return (int) ($response['aggregations']['total']['value']
                        ?? $response['hits']['total']['value']
                        ?? 0);
                }
                $response = $this->client->count($params);
                return $response['count'] ?? 0;
            }

            // 字段计数走 value_count；aggregate 会写入 $this->aggregations，用完还原避免污染后续查询
            $alias = 'count_' . $column;
            $previousAggregations = $this->aggregations;
            try {
                $aggResult = $this->aggregate('value_count', $column, $alias);
            } finally {
                $this->aggregations = $previousAggregations;
            }
            $firstItem = $aggResult->first();
            $value = is_array($firstItem) ? ($firstItem[$alias] ?? null) : null;
            if (is_array($value)) {
                return (int) ($value['value'] ?? 0);
            }
            return (int) ($value ?? 0);
        } catch (InvalidArgumentException $e) {
            // 调用方写错了查询，不参与降级
            throw $e;
        } catch (Throwable $e) {
            $errorMsg = "ES Count failed: {$e->getMessage()}";
            Log::error($errorMsg, ['exception' => $e]);

            if ($this->config['throw_exceptions']) {
                throw new \RuntimeException($errorMsg, 500, $e);
            }

            return 0;
        }
    }

    /**
     * 聚合查询
     */
    public function aggregate($type, $field, $alias, array $options = [])
    {
        try {
            $this->aggregations[$alias] = [
                $type => array_merge(['field' => $field], $options)
            ];

            $params = $this->buildParams();
            $params['size'] = 0; // 不需要返回文档，只需要聚合结果
            $response = $this->client->search($params);

            $result = new Collection();
            if (isset($response['aggregations'][$alias])) {
                // 指标聚合响应形如 {"value": x}，没有以聚合类型命名的子键
                $agg = $response['aggregations'][$alias];
                $result->push([$alias => is_array($agg) && isset($agg[$type]) ? $agg[$type] : $agg]);
            }

            return $result;
        } catch (InvalidArgumentException $e) {
            // 调用方写错了查询，不参与降级
            throw $e;
        } catch (Throwable $e) {
            $errorMsg = "ES Aggregate failed: {$e->getMessage()}";
            Log::error($errorMsg, ['exception' => $e]);

            if ($this->config['throw_exceptions']) {
                throw new \RuntimeException($errorMsg, 500, $e);
            }

            return new Collection();
        }
    }

    public function whereNested($path, \Closure $callback, $boolean = 'must')
    {
        $this->assertBooleanClause($boolean);
        $subBuilder = $this->newSubBuilder();
        //拼接完整路径
        $fullPath = isset($this->fieldPrefix) && $this->fieldPrefix ? $this->fieldPrefix . '.' . $path : $path;
        //设置子构建器前缀（保证 where() 内拼接正确字段）
        $subBuilder->useFieldPrefix($fullPath);
        //执行子查询
        $callback($subBuilder);
        //提取子查询 DSL
        $subBool = $subBuilder->dsl['query']['bool'] ?? [];
        //检查子条件是否为空
        $hasConditions = false;
        foreach ($subBool as $type => $conditions) {
            if (!empty($conditions)) {
                $hasConditions = true;
                break;
            }
        }
        if (!$hasConditions) {
            Log::warning('Closure in whereNested() contains no valid conditions');
            return $this;
        }

        $this->assertShouldSemanticsAreExplicit($subBool, sprintf('whereNested("%s") closure', $fullPath));

        //将 nested 查询拼接进主 DSL
        $this->dsl['query']['bool'][$boolean][] = [
            'nested' => [
                'path'  => $fullPath,
                'query' => ['bool' => $subBool],
            ]
        ];
        return $this;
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

    /**
     * 清除指定索引的所有缓存
     */
    public static function clearIndexCache(string $index)
    {
        // 递增索引缓存版本号：所有缓存键都带该版本，无需依赖 store 的 tags 支持
        $key = self::indexCacheVersionKey($index);
        try {
            $current = (int) (Cache::get($key) ?? 0);
            Cache::forever($key, $current + 1);
        } catch (Throwable $e) {
            Log::warning('Failed to bump index cache version', [
                'index' => $index,
                'exception' => $e,
            ]);
        }
    }

    /**
     * 记录查询日志
     */
    protected function logQuery(array $params)
    {
        if ($this->config['log_queries']) {
            $this->dslLogger()->debug('ES Query executed', [
                'index' => $this->index,
                'params' => $params,
                'cache_used' => $this->useCache,
            ]);
        }
    }

    /**
     * 实现QueryBuilder接口方法
     */
    public function from($table, $as = null)
    {
        // 对于ES，这里可以设置索引
        return $this->switchIndex($as ? $table . '_' . $as : $table);
    }

    /**
     * 实现QueryBuilder接口方法
     */
    public function toSql()
    {
        $this->assertShouldSemanticsAreExplicit($this->dsl['query']['bool'] ?? [], 'query');

        // 返回实际会下发的 DSL（含 msm 归一），但不修改构建器内部状态
        return json_encode($this->normalizeMinimumShouldMatch($this->dsl), JSON_PRETTY_PRINT);
    }

    // 实现其他必要的QueryBuilder接口方法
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

    public function newQuery()
    {
        return $this->newSubBuilder();
    }

    // 明确标记不支持的接口方法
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

    /**
     * 使用 Elasticsearch Scroll API 进行分页查询
     * 适用于大数据集的高效检索
     * 仅对超大结果集（>10,000 条）使用 scroll 分页
     * 合理设置 scroll 参数（如 '1m' 表示1分钟），避免长时间占用 ES 资源
     * 第一页请求会返回 scroll_id，后续页请求需携带此 ID
     * 完成数据获取后，调用 clearScroll 方法释放资源
     * 当 scroll_id 过期或无效时，需引导用户重新从第一页开始
     * 慎用scrollPaginate：仅在非实时批量处理时替代，不适合用户交互或动态数据场景。
     * scroll 只能顺序翻页；使用默认 session 存储时跳页会抛异常，自定义回调时顺序由调用方保证。
     * @note
     * $storeScrollIdCallback 从请求头获取
     * @param int $perPage 每页记录数
     * @param string $scroll 滚动上下文保持时间
     * @return LengthAwarePaginator
     */
    public function scrollPaginate(int $perPage = 15, string $scroll = '1m', $storeScrollIdCallback = null)
    {
        try {
            // 获取请求的页码
            $page = request()->page ?? 1;
            $page = max(1, $page);

            // 构建基本参数以获取总记录数
            $countParams = $this->buildParams(true);
            unset($countParams['_source']);
            if(isset($countParams['body']['sort'])){
                unset($countParams['body']['sort']);
            }
            $countResponse = $this->client->count($countParams);
            $total = $countResponse['count'] ?? 0;

            // 计算最大允许的页码
            $maxPage = ceil($total / $perPage);
            $maxPage = max(1, $maxPage);
            $page = min($page, $maxPage);
            $page = (int) $page;

            // scroll 只能顺序推进：使用默认 session 存储时校验页码连续，避免把「下一批」标成任意页
            $usesSession = !is_callable($storeScrollIdCallback);
            if ($usesSession && $page > 1) {
                $expectedPage = (int) session()->get('es_scroll_page', 0) + 1;
                if ($page !== $expectedPage) {
                    throw new RuntimeException(
                        "Scroll pagination is sequential only: expected page {$expectedPage}, got {$page}. Restart from page 1.",
                        400
                    );
                }
            }

            // 如果是第一页，创建新的 scroll 上下文
            if ($page === 1) {
                // 构建初始搜索参数 - 包含排序
                $params = $this->buildParams();
                $params['size'] = $perPage;
                $params['scroll'] = $scroll;

                // 记录查询日志
                $this->logQuery($params);

                $response = $this->client->search($params);
                $scrollId = $response['_scroll_id'];
                $items = $this->processResults($response);

                // 存储 scroll_id
                if (is_callable($storeScrollIdCallback)) {
                    // 自定义存储逻辑（如返回给客户端）
                    $storeScrollIdCallback($scrollId);
                } else {
                    // 默认使用 session
                    session()->put('es_scroll_id', $scrollId);
                    session()->put('es_scroll_page', 1);
                }
            } else {
                // 获取 scroll_id
                if (is_callable($storeScrollIdCallback)) {
                    // 从自定义逻辑获取
                    $scrollId = $storeScrollIdCallback();
                } else {
                    // 从 session 获取
                    $scrollId = session()->get('es_scroll_id');
                }

                if (!$scrollId) {
                    throw new \RuntimeException('Scroll ID not found. Please start from page 1.');
                }

                // 使用 scroll_id 继续检索 - 只包含必要参数，不包含排序
                $params = [
                    'scroll_id' => $scrollId,
                    'scroll' => $scroll
                ];

                $response = $this->client->scroll($params);
                $scrollId = $response['_scroll_id'];
                $items = $this->processResults($response);

                // 更新存储的 scroll_id
                if (is_callable($storeScrollIdCallback)) {
                    $storeScrollIdCallback($scrollId);
                } else {
                    session()->put('es_scroll_id', $scrollId);
                    session()->put('es_scroll_page', $page);
                }
            }

            // 创建并返回分页对象
            return new LengthAwarePaginator(
                $items,
                $total,
                $perPage,
                $page,
                ['path' => request()->url(), 'query' => request()->query()]
            );
        } catch (InvalidArgumentException $e) {
            // 调用方写错了查询，不参与降级
            throw $e;
        } catch (Throwable $e) {
            $errorMsg = "ES Scroll Paginate failed: {$e->getMessage()}";
            Log::error($errorMsg, ['exception' => $e]);

            if ($this->config['throw_exceptions']) {
                throw new \RuntimeException($errorMsg, 500, $e);
            }

            return new LengthAwarePaginator([], 0, $perPage);
        }
    }

    /**
     * @param $scrollId
     * @return bool
     * 添加清除 scroll 上下文的方法
     */
    public function clearScroll($scrollId)
    {
        try {
            $this->client->clearScroll([
                'scroll_id' => $scrollId
            ]);
            return true;
        } catch (\Exception $e) {
            Log::error('Failed to clear scroll: ' . $e->getMessage());
            return false;
        }
    }

    public function minimumShouldMatch($value)
    {
        if (!isset($this->dsl['query']['bool'])) {
            $this->dsl['query']['bool'] = [];
        }
        $this->dsl['query']['bool']['minimum_should_match'] = $value;
        return $this;
    }

    /**
     * 带操作符的 match 查询
     */
    public function whereMatch($field, $value, $operator = 'or', $boolean = 'must')
    {
        return $this->where($field, 'match', [
            'query' => $value,
            'operator' => $operator
        ], $boolean);
    }

    /**
     * 带 minimum_should_match 的 match 查询
     */
    public function whereMatchWithMinimumShouldMatch($field, $value, $minimumShouldMatch, $boolean = 'must')
    {
        return $this->where($field, 'match', [
            'query' => $value,
            'minimum_should_match' => $minimumShouldMatch
        ], $boolean);
    }

    /**
     * 带 slop 的 match_phrase 查询
     */
    public function whereMatchPhraseWithSlop($field, $value, $exa=[], $boolean = 'must')
    {
        return $this->where($field, 'match_phrase', array_merge([
            'query' => $value,
        ], $exa), $boolean);
    }

    /**
     * dis_max 查询
     */
    public function whereDisMax($queries, $tieBreaker = null, $boost = null, $boolean = 'must')
    {
        $disMaxParams = [
            'queries' => $queries
        ];

        if ($tieBreaker !== null) {
            $disMaxParams['tie_breaker'] = $tieBreaker;
        }

        if ($boost !== null) {
            $disMaxParams['boost'] = $boost;
        }

        return $this->where('dis_max', 'dis_max', $disMaxParams, $boolean);
    }

    /**
     * query_string 查询
     */
    public function whereQueryString($query, $fields = null, $boolean = 'must', bool $escape = true)
    {
        if ($escape && is_string($query)) {
            $query = EsQueryString::escapeQueryString($query);
        }
        $queryStringParams = [
            'query' => $query
        ];

        if ($fields !== null) {
            $queryStringParams['fields'] = $fields;
        }

        return $this->where('query_string', 'query_string', $queryStringParams, $boolean);
    }

    /**
     * multi_match 查询
     */
    public function whereMultiMatch($query, $fields, $boolean = 'must')
    {
        $multiMatchParams = [
            'query' => $query,
            'fields' => $fields
        ];

        return $this->where('multi_match', 'multi_match', $multiMatchParams, $boolean);
    }

    /**
     * 通过数组批量构建查询条件，默认添加到should子句
     *
     * @param array $conditions 条件数组，格式: ['field1' => 'value1', 'field2' => 'value2']
     * @param string $boolean 条件类型(must/should/filter/must_not)
     * @param string $operator 查询操作符(默认match)
     * @return $this
     * @example
     * $builder->whereArray(["id" => "84638","isPi" => "1","tabIndex" => 0]);
     * $builder->whereArray($conditions, 'must', 'term'); // 使用must子句和term查询
     */
    public function whereArray(array $conditions, string $boolean = 'should', string $defaultOperator = 'match')
    {
        if (empty($conditions)) {
            Log::warning('条件不能为空！');
            return $this;
        }

        foreach ($conditions as $key => $value) {
            // 跳过空值条件
            if ($value === null) {
                continue;
            }
            // 三元组必须是列表；否则 ['query'=>..,'operator'=>..,'boost'=>..] 这类三键选项数组会被误判
            if (is_array($value) && array_is_list($value) && count($value) === 3) {
                [$field, $operator, $conditionValue] = $value;
                if (is_string($field) && is_string($operator) && $conditionValue !== null) {
                    $this->where($field, $operator, $conditionValue, $boolean);
                    continue;
                }
                // 跳过而不是回落到键值对：把整个数组当成值会拼出非法 DSL
                Log::warning('whereArray 三元组格式无效 (expect [field, operator, value])', [
                    'key' => $key,
                    'value' => $value
                ]);
                continue;
            }
            // 处理普通键值对条件
            $this->where($key, $defaultOperator, $value, $boolean);
        }
        return $this;
    }

    /**
     * @param array $mapping
     * @return $this
     * 加载 mapping（在使用 builder 前调用）
     */
    public function loadFieldMapping(array $mapping): self
    {
        $firstKey = array_key_first($mapping);
        $mapping=$mapping[$firstKey];
        $this->esFieldMapping = $mapping['mappings'];
        $this->fieldAnalyzers = [];
        if (isset($mapping['mappings']['properties'])) {
            $this->flattenFieldMapping('', $mapping['mappings']['properties']);
        } elseif (isset($mapping['properties'])) {
            $this->flattenFieldMapping('', $mapping['properties']);
        } else {
            $this->flattenFieldMapping('', $mapping);
        }
        return $this;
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

    /**
     *  ES sort
     */
    public function esSort(array $sort)
    {
        $this->dsl['sort'][] = $sort;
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
    /**
     * ES自定义聚合,获取总数量时候需要去重
     */
    public function returnSearchAggrCount(string $field)
    {
        $data = ['total' => [
            'cardinality' => [
                'field' => $field,
                'precision_threshold' => 40000
            ]
        ]];
        return $data;
    }

}
