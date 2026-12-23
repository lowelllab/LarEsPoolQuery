<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\Optimization\DslOptimizer;
use Lowell\EsQueryBuilder\Query\Optimization\QueryComplexityAnalyzer;

/** @internal 保留 buildParams 扩展点，最后统一优化、校验及记录实际发送的查询。 */
trait OptimizesQueries
{
    private function optimizationOptions(mixed $options, mixed $defaults): array
    {
        if (!is_array($defaults) || !is_array($options)) {
            throw new InvalidArgumentException('optimization must be an array.');
        }
        $options = array_replace_recursive($defaults, $options);
        $options['complexity'] ??= [];
        if (!is_array($options['complexity'])) {
            throw new InvalidArgumentException('optimization.complexity must be an array.');
        }
        return $options;
    }

    /** 可按查询对照优化前后的执行结果，独立配置的复杂度限制仍然有效。 */
    public function optimizeDsl(bool $enabled = true): self
    {
        $this->config['optimization']['enabled'] = $enabled;
        return $this;
    }

    /** 兼容原有格式化输出。 */
    public function toSql()
    {
        return $this->toDslJson(pretty: true);
    }

    /** 只展示 ES 请求的 body。SDK 的 index、routing 等外层参数不在其中。 */
    public function toDslJson(bool $pretty = false, bool $optimized = true): string
    {
        $body = (clone $this)->checkedParams()['body'];
        if ($optimized) {
            $body = $this->optimizeCheckedBody($body);
        }
        return QueryComplexityAnalyzer::encode($body, $pretty);
    }

    /** 仅读取构建的请求，预览超限信息时也不执行查询、不写日志、不触发拦截。 */
    public function queryStats(): array
    {
        $options = $this->config['optimization'];
        $body = (clone $this)->checkedParams()['body'];
        $optimized = $this->optimizeCheckedBody($body);
        return QueryComplexityAnalyzer::analyze(
            $body,
            $optimized === $body ? null : $optimized,
            $options['complexity'],
            prepared: true,
        );
    }

    /** 先验证子类完成改写的原始条件，再进行计数、按 ID 限定等内部变换。 */
    private function checkedParams(bool $count = false): array
    {
        $params = $this->buildParams($count);
        // ES 优先执行 URL 中的 q，正文中的租户等过滤条件会被忽略。缓存命中前也必须拒绝。
        if (isset($params['q'], $params['body']['query'])) {
            throw new InvalidArgumentException('Cannot combine top-level q with body.query. Use a query_string clause in body.query.');
        }
        $params['body'] = QueryValidator::normalizeBody($params['body'], validate: true);
        return SourceProjection::normalize($params, $this->select);
    }

    private function preparedParams(bool $count = false): array
    {
        $params = $this->checkedParams($count);
        return $count ? $this->prepareCount($params) : $this->finalizeParams($params);
    }

    private function prepareCount(array $params): array
    {
        $field = $params['body']['collapse']['field'] ?? null;
        $params = self::withoutHitOptions($params);
        unset($params['body']['aggs'], $params['body']['aggregations']);
        if ($field !== null) {
            $params['body']['aggs'] = $this->returnSearchAggrCount($field);
            $params = self::aggregationParams($params);
        } elseif (array_diff_key($params['body'], ['query' => true])) {
            // _count 只接收 query。不能丢弃子类注入的 post_filter、runtime_mappings 等。
            $params['size'] = 0;
            $params['body']['track_total_hits'] = true;
        }
        return $this->finalizeParams($params);
    }

    /** 按最终请求清除文档展示及分页参数，保留授权条件、路由和节点偏好。 */
    private static function withoutHitOptions(array $params): array
    {
        foreach ([
            'from', 'size', 'search_after', 'sort', 'collapse', 'track_total_hits', 'track_scores',
            '_source', '_source_includes', '_source_excludes', 'fields', 'docvalue_fields', 'stored_fields',
            'script_fields', 'highlight', 'explain', 'version', 'seq_no_primary_term',
        ] as $option) {
            unset($params[$option], $params['body'][$option]);
        }
        return $params;
    }

    /** ES 的 post_filter 只限制命中记录。构建器的聚合和去重总数应限定在同一结果范围内。 */
    private static function aggregationParams(array $params): array
    {
        $params['size'] = 0;
        if (isset($params['body']['post_filter'])) {
            if (isset($params['q']) || isset($params['body']['knn']) || isset($params['body']['retriever'])) {
                throw new InvalidArgumentException('Cannot apply post_filter to this aggregation query.');
            }
            $bool = ['filter' => [$params['body']['post_filter']]];
            if (isset($params['body']['query'])) {
                $bool['must'] = [$params['body']['query']];
            }
            $params['body']['query'] = ['bool' => $bool];
            unset($params['body']['post_filter']);
        }
        return $params;
    }

    /** 预览、统计与发送都只优化已校验的正文，避免重新展开查询容器。 */
    private function optimizeCheckedBody(array $body): array
    {
        return DslOptimizer::optimize($body, $this->config['optimization'], prepared: true);
    }

    private function finalizeParams(array $params): array
    {
        $body = $this->optimizeCheckedBody($params['body']);
        $limits = $this->config['optimization']['complexity'];
        // 默认无阈值，避免每次查询都多一次遍历和 JSON 编码。
        if (QueryComplexityAnalyzer::hasLimits($limits)) {
            $stats = QueryComplexityAnalyzer::analyze($body, limits: $limits, prepared: true);
            $warnings = $stats['warnings'];
            if ($warnings) {
                $rejected = ($limits['mode'] ?? 'warn') === 'throw';
                Telemetry::forClient($this->client)->complexity($stats, $rejected);
                if ($rejected) {
                    throw new InvalidArgumentException('ES query complexity limit exceeded: ' . implode(', ', $warnings));
                }
                $this->queryLog('warning', 'ES query complexity limit exceeded', ['warnings' => $warnings]);
            }
        }
        $params['body'] = $body;
        $this->debugRequest('Built ES params', $params);
        return $params;
    }
}
