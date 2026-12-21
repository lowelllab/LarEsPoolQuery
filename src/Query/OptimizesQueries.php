<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\Optimization\DslOptimizer;
use Lowell\EsQueryBuilder\Query\Optimization\QueryComplexityAnalyzer;
use Throwable;

/** @internal 保留 buildParams 扩展点，最后统一优化、校验及记录实际发送的查询。 */
trait OptimizesQueries
{
    private function optimizationOptions(mixed $options): array
    {
        $defaults = config('elasticsearch.query_builder.optimization', []);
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
        $body = (clone $this)->buildParams()['body'];
        if ($optimized) {
            $body = DslOptimizer::optimize($body, $this->config['optimization']);
        }
        return json_encode($body, JSON_THROW_ON_ERROR | ($pretty ? JSON_PRETTY_PRINT : 0));
    }

    /** 仅读取构建的请求，预览超限信息时也不执行查询、不写日志、不触发拦截。 */
    public function queryStats(): array
    {
        $options = $this->config['optimization'];
        $body = (clone $this)->buildParams()['body'];
        return QueryComplexityAnalyzer::analyze(
            $body,
            DslOptimizer::optimize($body, $options),
            $options['complexity'],
        );
    }

    private function preparedParams(bool $count = false): array
    {
        $params = $this->buildParams($count);
        if ($count) {
            unset($params['_source'], $params['body']['sort']);
            // 在复杂度检查和生成分页键之前确定聚合计数的实际请求。
            if (isset($params['body']['aggs']) || isset($this->dsl['collapse']['field'])) {
                $params['size'] = 0;
                if (!isset($this->dsl['collapse']['field'])) {
                    $params['body']['track_total_hits'] = true;
                }
            }
        }
        return $this->finalizeParams($params);
    }

    private function finalizeParams(array $params): array
    {
        $options = $this->config['optimization'];
        $body = DslOptimizer::optimize($params['body'], $options);
        $limits = $options['complexity'];
        // 默认无阈值，避免每次查询都多一次遍历和 JSON 编码。
        if (QueryComplexityAnalyzer::hasLimits($limits)) {
            $warnings = QueryComplexityAnalyzer::analyze($body, $body, $limits)['warnings'];
            if ($warnings) {
                if (($limits['mode'] ?? 'warn') === 'throw') {
                    throw new InvalidArgumentException('ES query complexity limit exceeded: ' . implode(', ', $warnings));
                }
                try {
                    $this->dslLogger()->warning('ES query complexity limit exceeded', ['warnings' => $warnings]);
                } catch (Throwable) {
                    // 告警通道不可用不应影响查询。
                }
            }
        }
        $params['body'] = $body;
        if (!empty($this->config['log_queries'])) {
            $this->debugDsl('Built ES params', ['params' => json_encode($params, JSON_UNESCAPED_UNICODE)]);
        }
        return $params;
    }
}
