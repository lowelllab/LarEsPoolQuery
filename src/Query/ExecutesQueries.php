<?php

namespace Lowell\EsQueryBuilder\Query;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use UnexpectedValueException;

/** @internal 生成请求参数、执行查询，并统一处理命中记录和聚合结果。 */
trait ExecutesQueries
{
    /** 仅在 find 的临时副本上启用，保留文档本身的 sort / _sort 字段。 */
    private bool $singleDocument = false;
    private bool $includeIndex = false;

    /** 显式保留命中的物理索引名，便于区分别名下同 ID 的文档。 */
    public function withIndexMetadata(bool $enabled = true): static
    {
        self::checkIndexProjection($enabled, $this->fieldAliases);
        $this->includeIndex = $enabled;
        return $this;
    }

    private static function checkIndexProjection(bool $enabled, array $aliases): void
    {
        if ($enabled && in_array('_index', $aliases, true)) {
            throw new InvalidArgumentException('The _index alias conflicts with withIndexMetadata().');
        }
    }

    /** 让结果缓存、全集切片和 Scroll 会话使用同一投影标识，保持默认键兼容。 */
    private function projectionIdentity(array $params): array
    {
        $projection = $this->includeIndex ? ['aliases' => $this->fieldAliases, 'include_index' => true] : $this->fieldAliases;
        // 宿主可以改写最终请求，但 documentSource 只公开构建器声明的字段。
        // 能返回 fields 的请求即使声明为空，也须避开旧版未隔离的缓存和 Scroll 会话。
        $options = ['script_fields' => true, 'fields' => true, 'docvalue_fields' => true, 'stored_fields' => true];
        $scripts = $this->dsl['script_fields'] ?? [];
        if (!$scripts && !array_intersect_key($options, $params['body']) && !array_intersect_key($options, $params)) {
            return $projection;
        }
        $names = array_keys($scripts);
        sort($names, SORT_STRING);
        return ['projection' => $projection, 'script_fields' => $names];
    }

    protected function buildParams(bool $count = false)
    {
        $params = ['index' => $this->index, 'body' => $this->compiledDsl()];
        if (!empty($this->select)) {
            $params['_source'] = $this->select;
        }
        if (!$count) {
            $params = SearchAfterPaginator::apply($params, $this->offset, $this->limit, $this->searchAfter);
        }

        if (!$count && !empty($this->aggregations)) {
            $params['body']['aggs'] = $this->aggregations;
        }
        if (isset($this->preference)) {
            $params['preference'] = $this->preference;
        }

        return $params;
    }

    /**
     * 处理查询结果
     */
    protected function processResults(array $response)
    {
        return (new Collection($response['hits']['hits'] ?? []))->map(function ($hit) {
            $source = $this->documentSource($hit);
            if ($this->singleDocument) {
                return $source;
            }
            $source['_sort'] = $hit['sort'] ?? null;
            if (!array_key_exists('sort', $source)) {
                $source['sort'] = $hit['sort'] ?? null;
            }
            return $source;
        });
    }

    /**
     * GET 与搜索命中共用字段别名。响应中的 ID 优先于文档内同名字段。
     * @param array{_id:string|int, _index?:mixed, _source?:array|null, fields?:array, ...} $hit
     * @return array{_id:string|int, ...}
     */
    private function documentSource(array $hit): array
    {
        $source = $hit['_source'] ?? [];
        if ($this->fieldAliases) {
            $source = FieldProjection::apply($source, $this->fieldAliases);
        }
        $scripts = $this->dsl['script_fields'] ?? [];
        if ($scripts && isset($hit['fields'])) {
            // 只返回显式请求的脚本字段，保留 ES 的多值数组和同名 _source 字段。
            $fields = array_intersect_key($hit['fields'], $scripts);
            if ($fields) {
                if (array_key_exists('_fields', $source)) {
                    throw new UnexpectedValueException('Script fields conflict with the projected _fields key.');
                }
                $source['_fields'] = $fields;
            }
        }
        $source['_id'] = $hit['_id'];
        if ($this->includeIndex) {
            if (array_key_exists('_index', $source)) {
                throw new UnexpectedValueException('Index metadata conflicts with the projected _index key.');
            }
            $source['_index'] = self::hitIndex($hit);
        }
        return $source;
    }

    private static function hitIndex(array $hit): string
    {
        if (!is_string($hit['_index'] ?? null) || trim($hit['_index']) === '') {
            throw new UnexpectedValueException('Missing Elasticsearch hit _index.');
        }
        return $hit['_index'];
    }

    public function get($columns = ['*'])
    {
        $this->assertResultWindow();
        $query = $columns === ['*'] ? $this : (clone $this)->select($columns);
        // 请求挂起后原对象可能被改写。无论是否使用缓存，都按发起时的投影与脚本字段整形。
        if ($query === $this && ($this->activeCache !== null || \Fiber::getCurrent() !== null)) {
            $query = clone $this;
        }
        if ($query->useCache) {
            return $query->getCachedResults();
        }
        return $query->processResults($query->searchResponse($query->preparedParams()));
    }

    /** 在结果整形和写缓存之前检查原始响应，子类自定义 processResults 也不能绕过。 */
    private function searchResponse(array $params): array
    {
        $response = $this->client->search($params);
        ResponseGuard::assertComplete($response);
        $hits = $response['hits']['hits'] ?? null;
        if (!is_array($hits) || !array_is_list($hits)) {
            throw new UnexpectedValueException('Elasticsearch returned invalid search hits.');
        }
        foreach ($hits as $hit) {
            if (!is_array($hit) || !isset($hit['_id'])) {
                throw new UnexpectedValueException('Elasticsearch returned a malformed search hit.');
            }
        }
        return $response;
    }

    /**
     * 获取第一条记录
     */
    public function first($columns = ['*'])
    {
        return (clone $this)->take(1)->get($columns)->first();
    }

    /**
     * 在当前查询范围内按 ID 查找，忽略分页。仅在确认未命中时返回 null。
     */
    public function find($id, $columns = ['*'])
    {
        return $this->lookupDocument(false, ...func_get_args());
    }

    /** 通过一次搜索确认当前条件下恰好一条命中。重复 ID 不根据排序任取一条。 */
    public function findUnique($id, $columns = ['*']): ?Collection
    {
        return $this->lookupDocument(true, ...func_get_args());
    }

    private function lookupDocument(bool $unique, mixed $id, mixed $columns = ['*'], mixed ...$extra): ?Collection
    {
        $id = WriteGuard::id($id);
        $query = clone $this;
        $query->skip(0)->take(0)->clearSearchAfter();
        // 保留 find 的原始约定。默认 ['*'] 继承投影，显式字符串 '*' 则重新选择全部列。
        if ($columns !== ['*']) {
            $query->select(is_array($columns) ? $columns : [$columns, ...$extra]);
        }

        // 必须在 buildParams() 之后判断，子类可能在此注入租户过滤、路由或投影。
        $params = $query->checkedParams();
        if (!$unique && $query->canGetById($params)) {
            $hit = $query->getById($id, $params);
            // 其他进程可能在解析映射后把物理索引替换为同名别名。GET 不执行别名过滤，
            // 只有响应确认实际物理名时才能交付文档，否则用原始请求按 ID 搜索。
            if ($hit !== null && ($hit['_index'] ?? null) !== $params['index']) {
                self::clearMappingCache($params['index']);
                $hit = $query->searchById($id, $params);
            }
        } else {
            $hit = $query->searchById($id, $params, $unique);
        }
        if ($hit === null) {
            return null;
        }
        if ((string) ($hit['_id'] ?? '') !== $id) {
            throw new UnexpectedValueException('Elasticsearch returned a missing or unexpected document ID.');
        }
        // 与 PIT 迭代一样交给宿主的结果处理器，禁止在记录被过滤后回退到原始文档。
        $query->singleDocument = true;
        $rows = $query->processResults(['hits' => ['hits' => [$hit]]]);
        $row = $rows->first();
        if (($unique || $query->includeIndex) && !$rows->isEmpty()) {
            if ($rows->count() !== 1 || ($row['_id'] ?? null) !== $hit['_id']) {
                throw new UnexpectedValueException('Document processResults must preserve the single hit and its _id.');
            }
            if ($query->includeIndex && ($row['_index'] ?? null) !== self::hitIndex($hit)) {
                throw new UnexpectedValueException('Document processResults must preserve _index.');
            }
        }
        return $row === null ? null : new Collection($row);
    }

    private function canGetById(array $params): bool
    {
        $body = $params['body'];
        if (isset($body['_source'])) {
            // GET 只能传 URL 选项。逗号字段不能无损编码，复杂的宿主过滤也留给 ID 搜索。
            $fields = $body['_source'];
            if (!is_array($fields) || !array_is_list($fields)) {
                return false;
            }
            foreach ($fields as $field) {
                if (str_contains($field, ',')) {
                    return false;
                }
            }
            unset($body['_source']);
        }
        if ($this->health === false || $this->config['skip_bootstrap'] || !$this->esFieldMapping || $this->mappingSources
            || $params['index'] !== $this->index
            || array_diff(array_keys($params), ['index', 'body', 'preference', 'routing'])
            || $body !== ['query' => ['bool' => ['must' => [], 'should' => [], 'filter' => [], 'must_not' => []]]]) {
            return false;
        }
        // 管理器会使共享映射失效。旧实例也必须使用当前映射，命中缓存时没有额外请求。
        $this->bootstrapFieldMapping();
        return !empty($this->esFieldMapping) && !$this->mappingSources;
    }

    private function getById(string $id, array $params): ?array
    {
        if (isset($params['body']['_source'])) {
            // _source_includes 保留 true / false 的字段名语义，避免作为开关解析。
            $params['_source_includes'] = $params['body']['_source'];
        }
        unset($params['body']);
        try {
            $response = $this->client->get($params + ['id' => $id]);
        } catch (Throwable $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            // 7.x 在异常消息中携带 JSON，8/9 提供 PSR 响应。索引不存在也会返回 404。
            $http = is_callable([$e, 'getResponse']) ? $e->getResponse() : null;
            $body = $http instanceof ResponseInterface ? (string) $http->getBody() : $e->getMessage();
            $response = json_decode($body, true);
            if (isset($response['error']) || ($response['found'] ?? null) !== false) {
                throw $e;
            }
        }
        ResponseGuard::assertComplete($response);
        return ($response['found'] ?? null) === false ? null : $response;
    }

    private function searchById(string $id, array $params, bool $unique = false): ?array
    {
        if (isset($params['q']) || isset($params['body']['knn']) || isset($params['body']['retriever'])) {
            throw new InvalidArgumentException('find() requires a query that can be constrained by document ID.');
        }
        // 外层限制 ID，保留原始 should 分组的 minimum_should_match 默认值。
        $bool = ['filter' => [['ids' => ['values' => [$id]]]]];
        if (isset($params['body']['query'])) {
            $bool['must'] = [$params['body']['query']];
        }
        $params['body']['query'] = ['bool' => $bool];
        unset($params['body']['size']);
        $params['size'] = 1;
        if ($unique) {
            // 只取一条正文，使用同一次请求的精确总数判重，避免两次搜索间别名切换。
            foreach ([$params, $params['body']] as $options) {
                if (($options['from'] ?? 0) !== 0 || array_intersect(
                    ['search_after', 'scroll', 'pit', 'slice', 'terminate_after', 'collapse'], array_keys($options),
                )) {
                    throw new InvalidArgumentException('findUnique() requires an unpaged, uncollapsed ID search.');
                }
            }
            unset($params['track_total_hits']);
            $params['body']['track_total_hits'] = true;
            $params['allow_partial_search_results'] = false;
        }
        $response = $this->searchResponse($this->finalizeParams($params));
        $hits = $response['hits']['hits'];
        if ($unique) {
            $total = ResponseGuard::exactTotal($response, 'findUnique()');
            if ($total > 1) {
                throw new UnexpectedValueException('findUnique() matched multiple documents. Narrow the index or query scope.');
            }
            if (count($hits) !== $total) {
                throw new UnexpectedValueException('findUnique() hit count does not match the returned documents.');
            }
        }
        return $hits[0] ?? null;
    }

    /** count 和分页走同一个计数入口，由外层按各自的返回类型处理异常。 */
    private function queryTotal(?array $params = null): int
    {
        $params ??= $this->preparedParams(true);
        $missing = 0;

        // 只按当前计数请求的用途读取结果，普通搜索响应中同名的用户指标不能用作总数。
        if (isset($params['body']['aggs'])) {
            $response = $this->client->search($params);
            ResponseGuard::assertComplete($response);
            $total = $response['aggregations']['total']['value'] ?? null;
            // 保留自定义 returnSearchAggrCount() 只请求 total 的行为。
            if (isset($params['body']['aggs']['missing_group']['missing'])) {
                $missing = $response['aggregations']['missing_group']['doc_count'] ?? null;
            }
        } elseif (isset($params['body']['track_total_hits'])) {
            $response = $this->client->search($params);
            ResponseGuard::assertComplete($response);
            $hits = $response['hits']['total'] ?? null;
            $total = is_array($hits)
                ? (($hits['relation'] ?? 'eq') === 'eq' ? ($hits['value'] ?? null) : null)
                : $hits;
        } else {
            $response = $this->client->count($params);
            ResponseGuard::assertComplete($response);
            $total = $response['count'] ?? null;
        }
        if (!is_int($total) || $total < 0 || !is_int($missing) || $missing < 0
            || ($missing > 0 && $total === PHP_INT_MAX)) {
            throw new UnexpectedValueException('Elasticsearch returned an invalid or incomplete count.');
        }
        return $missing > 0 ? $total + 1 : $total;
    }

    /**
     * 获取记录总数
     */
    public function count($column = '*')
    {
        try {
            if ($column === '*') {
                return $this->queryTotal();
            }

            $alias = 'count_' . $column;
            $metric = $this->executeAggregation('value_count', $column, $alias, []);
            $total = $metric['value'] ?? null;
            if (!is_int($total) || $total < 0) {
                throw new UnexpectedValueException('Elasticsearch returned an invalid or incomplete field count.');
            }
            return $total;
        } catch (InvalidArgumentException|UnexpectedValueException $e) {
            // 无效查询或部分响应不能降级成看似有效的零值。
            throw $e;
        } catch (Throwable $e) {
            $this->queryFailure('query.count', $e, !$this->config['throw_exceptions']);
            if ($this->config['throw_exceptions']) {
                throw new \RuntimeException("ES Count failed: {$e->getMessage()}", 500, $e);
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
            $agg = $this->executeAggregation($type, $field, $alias, $options);
            return $agg === null ? new Collection() : new Collection([[$alias => $agg]]);
        } catch (InvalidArgumentException|UnexpectedValueException $e) {
            // 不将部分聚合降级为空集合。
            throw $e;
        } catch (Throwable $e) {
            $this->queryFailure('query.aggregate', $e, !$this->config['throw_exceptions']);
            if ($this->config['throw_exceptions']) {
                throw new \RuntimeException("ES Aggregate failed: {$e->getMessage()}", 500, $e);
            }

            return new Collection();
        }
    }

    /** 聚合只作用于当前匹配范围，临时指标及分页状态不得写回原查询。 */
    private function executeAggregation($type, $field, $alias, array $options): mixed
    {
        $query = clone $this;
        $query->skip(0)->take(0)->clearSearchAfter();
        $query->aggregations = [$alias => [$type => array_merge(['field' => $field], $options)]];
        $params = self::aggregationParams(self::withoutHitOptions($query->checkedParams()));
        $response = $query->client->search($query->finalizeParams($params));
        ResponseGuard::assertComplete($response);
        $agg = $response['aggregations'][$alias] ?? null;
        return is_array($agg) && isset($agg[$type]) ? $agg[$type] : $agg;
    }

    /** collapse 把缺失值折叠成一组，cardinality 只估算有值的组。单独统计缺失文档以避免占用业务值。 */
    public function returnSearchAggrCount(string $field)
    {
        return [
            'total' => ['cardinality' => ['field' => $field, 'precision_threshold' => 40000]],
            'missing_group' => ['missing' => ['field' => $field]],
        ];
    }
}
