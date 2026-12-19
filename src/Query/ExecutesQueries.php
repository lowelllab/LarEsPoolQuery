<?php

namespace Lowell\EsQueryBuilder\Query;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use Throwable;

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

        if (!empty($this->config['log_queries'])) {
            $this->dslLogger()->debug('Built ES params', ['params' => json_encode($params, JSON_UNESCAPED_UNICODE)]);
        }
        return $params;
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

    public function get($columns = ['*'])
    {
        if ($columns !== ['*']) {
            $this->select($columns);
        }
        if ($this->useCache) {
            return $this->getCachedResults();
        }
        return $this->processResults($this->client->search($this->buildParams()));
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

    /** count 和分页走同一个计数入口，由外层按各自的返回类型处理异常。 */
    private function queryTotal(): int
    {
        $params = $this->buildParams(true);
        unset($params['_source'], $params['body']['sort']);

        // _count 不支持聚合，collapse 的去重计数通过 cardinality 返回。
        if (isset($this->dsl['collapse']['field']) || isset($params['body']['aggs'])) {
            $params['size'] = 0;
            $response = $this->client->search($params);
            return (int) ($response['aggregations']['total']['value']
                ?? $response['hits']['total']['value']
                ?? 0);
        }
        return $this->client->count($params)['count'] ?? 0;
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
