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

    /** GET 与搜索命中共用字段别名。响应中的 ID 优先于文档内同名字段。 */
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
        return $source;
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
        $id = WriteGuard::id($id);
        $query = clone $this;
        $query->skip(0)->take(0)->clearSearchAfter();
        if ($columns !== ['*']) {
            $query->select(is_array($columns) ? $columns : array_slice(func_get_args(), 1));
        }

        // 必须在 buildParams() 之后判断，子类可能在此注入租户过滤、路由或投影。
        $params = $query->checkedParams();
        if ($query->canGetById($params)) {
            $hit = $query->getById($id, $params);
            // 其他进程可能在解析映射后把物理索引替换为同名别名。GET 不执行别名过滤，
            // 只有响应确认实际物理名时才能交付文档，否则用原始请求按 ID 搜索。
            if ($hit !== null && ($hit['_index'] ?? null) !== $params['index']) {
                self::clearMappingCache($params['index']);
                $hit = $query->searchById($id, $params);
            }
        } else {
            $hit = $query->searchById($id, $params);
        }
        if ($hit === null) {
            return null;
        }
        if ((string) ($hit['_id'] ?? '') !== $id) {
            throw new UnexpectedValueException('Elasticsearch returned a missing or unexpected document ID.');
        }
        // 与 PIT 迭代一样交给宿主的结果处理器，禁止在记录被过滤后回退到原始文档。
        $query->singleDocument = true;
        $row = $query->processResults(['hits' => ['hits' => [$hit]]])->first();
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

    private function searchById(string $id, array $params): ?array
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
        $hits = $this->searchResponse($this->finalizeParams($params))['hits']['hits'];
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
