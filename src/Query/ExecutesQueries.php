<?php

namespace Lowell\EsQueryBuilder\Query;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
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
    protected function buildParams(bool $count = false)
    {
        $params = ['index' => $this->index, 'body' => $this->compiledDsl()];
        if (!empty($this->select)) {
            $params['_source'] = $this->select;
        }
        if (!$count) {
            $params = SearchAfterPaginator::apply($params, $this->offset, $this->limit, $this->searchAfter);
        }

        if (!empty($this->aggregations)) {
            $params['body']['aggs'] = $this->aggregations;
        } elseif ($count && isset($params['body']['collapse'])) {
            if (!empty($params['body']['collapse']['field'])) {
                $params['body']['aggs'] = $this->returnSearchAggrCount($params['body']['collapse']['field']);
                $params['body']['size'] = 0;
            }
            unset($params['body']['collapse']);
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
        return collect($response['hits']['hits'] ?? [])->map(function ($hit) {
            $source = $this->documentSource($hit);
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
            $aliased = [];
            foreach ($source as $field => $value) {
                $aliased[$this->fieldAliases[$field] ?? $field] = $value;
            }
            $source = $aliased;
        }
        $source['_id'] = $hit['_id'];
        return $source;
    }

    public function get($columns = ['*'])
    {
        $this->assertResultWindow();
        if ($columns !== ['*']) {
            $this->select($columns);
        }
        if ($this->useCache) {
            return $this->getCachedResults();
        }
        return $this->processResults($this->searchResponse($this->preparedParams()));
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
        $this->take(1);
        $results = $this->get($columns);
        return $results->first();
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
        $params = $query->buildParams();
        $hit = $query->canGetById($params)
            ? $query->getById($id, $params)
            : $query->searchById($id, $params);
        if ($hit === null) {
            return null;
        }
        if ((string) ($hit['_id'] ?? '') !== $id) {
            throw new UnexpectedValueException('Elasticsearch returned a missing or unexpected document ID.');
        }
        return collect($query->documentSource($hit));
    }

    private function canGetById(array $params): bool
    {
        // GET 不会应用别名过滤器。只有已解析的物理索引、空查询才走实时读取。
        return !$this->config['skip_bootstrap'] && $this->esFieldMapping && !$this->mappingSources
            && $params['index'] === $this->index
            && !array_diff(array_keys($params), ['index', 'body', '_source', 'preference', 'routing'])
            && $params['body'] === ['query' => ['bool' => ['must' => [], 'should' => [], 'filter' => [], 'must_not' => []]]];
    }

    private function getById(string $id, array $params): ?array
    {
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

        // _count 不支持聚合，collapse 的去重计数通过 cardinality 返回。
        if (isset($this->dsl['collapse']['field']) || isset($params['body']['aggs'])) {
            $response = $this->client->search($params);
            ResponseGuard::assertComplete($response);
            $total = $response['aggregations']['total']['value'] ?? null;
            if ($total === null && !isset($this->dsl['collapse']['field'])) {
                $hits = $response['hits']['total'] ?? null;
                $total = is_array($hits)
                    ? (($hits['relation'] ?? 'eq') === 'eq' ? ($hits['value'] ?? null) : null)
                    : $hits;
            }
        } else {
            $response = $this->client->count($params);
            ResponseGuard::assertComplete($response);
            $total = $response['count'] ?? null;
        }
        if (!is_int($total) || $total < 0) {
            throw new UnexpectedValueException('Elasticsearch returned an invalid or incomplete count.');
        }
        return $total;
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
        } catch (InvalidArgumentException|UnexpectedValueException $e) {
            // 无效查询或部分响应不能降级成看似有效的零值。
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

            $params = $this->preparedParams();
            $params['size'] = 0; // 不需要返回文档，只需要聚合结果
            $response = $this->client->search($params);
            ResponseGuard::assertComplete($response);

            $result = new Collection();
            if (isset($response['aggregations'][$alias])) {
                // 指标聚合响应形如 {"value": x}，没有以聚合类型命名的子键
                $agg = $response['aggregations'][$alias];
                $result->push([$alias => is_array($agg) && isset($agg[$type]) ? $agg[$type] : $agg]);
            }

            return $result;
        } catch (InvalidArgumentException|UnexpectedValueException $e) {
            // 不将部分聚合降级为空集合。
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
