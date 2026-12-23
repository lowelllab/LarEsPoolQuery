<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Query\Optimization;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryValidator;
use Lowell\EsQueryBuilder\Support\QueryStructure;
use stdClass;

/** @internal 统计显式 DSL 节点。不会推测分词、terms lookup 或 Lucene 重写后的子句数量。 */
final class QueryComplexityAnalyzer
{
    private const LIMITS = [
        'max_depth' => 'max_depth',
        'max_nested' => 'nested_count',
        'max_clauses' => 'leaf_count',
        'max_terms_values' => 'max_terms_values',
        'max_total_terms_values' => 'terms_values',
        'max_dsl_bytes' => 'optimized_bytes',
    ];

    /** 默认没有阈值，普通请求可以完全跳过遍历和序列化。 */
    public static function hasLimits(array $limits = []): bool
    {
        return self::thresholds($limits) !== [];
    }

    /** 与 SDK 7/8/9 一样保留整数值浮点数的 .0。预览和计量仍严格拒绝无效 UTF-8。 */
    public static function encode(array $body, bool $pretty = false): string
    {
        return json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | ($pretty ? JSON_PRETTY_PRINT : 0));
    }

    /**
     * 顶层计数属于优化后的查询。字节数包含完整请求体，计数仅含 query 与 post_filter。
     * 只返回超限信息，由调用方按 mode 决定告警或拒绝执行，便于超限后仍可查看统计。
     */
    public static function analyze(array $body, ?array $optimized = null, array $limits = [], bool $prepared = false): array
    {
        $thresholds = self::thresholds($limits);
        if (!$prepared) {
            // Collection 内部可能直接调用子对象的 jsonSerialize，先限制结构深度，再让 JSON 编码器处理值。
            $body = QueryValidator::normalizeBody($body, validate: false);
            if ($optimized !== null) {
                $optimized = QueryValidator::normalizeBody($optimized, validate: false);
            }
        }
        // 先编码，再遍历。无效 UTF-8、过深或循环引用的输入应直接抛出 JsonException。
        $bytes = strlen(self::encode($body));
        // 单个最终请求只编码一次。独立的两个请求即使 === 也可能含有不同符号的 0.0。
        $optimizedBytes = $optimized === null ? $bytes : strlen(self::encode($optimized));
        $before = self::counts($body);
        $stats = $optimized === null || $body === $optimized ? $before : self::counts($optimized);
        $stats['before'] = $before;
        $stats['dsl_bytes'] = $bytes;
        $stats['optimized_bytes'] = $optimizedBytes;
        $stats['warnings'] = [];
        foreach ($thresholds as $key => $limit) {
            $actual = $stats[self::LIMITS[$key]];
            if ($actual > $limit) {
                $stats['warnings'][] = sprintf('%s exceeded (%d > %d)', $key, $actual, $limit);
            }
        }
        return $stats;
    }

    /** @return array<string, int> */
    private static function thresholds(array $limits): array
    {
        if (!$limits) {
            return [];
        }
        $enabled = filter_var($limits['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) {
            throw new InvalidArgumentException('optimization.complexity.enabled must be a boolean.');
        }
        if (!in_array($limits['mode'] ?? 'warn', ['warn', 'throw'], true)) {
            throw new InvalidArgumentException('optimization.complexity.mode must be warn or throw.');
        }

        $thresholds = [];
        foreach (self::LIMITS as $key => $_) {
            $value = $limits[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if ((!is_int($value) && !is_string($value))
                || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                throw new InvalidArgumentException("optimization.complexity.{$key} must be a non-negative integer.");
            }
            $thresholds[$key] = (int) $value;
        }
        return $enabled ? $thresholds : [];
    }

    /** @return array<string, int> */
    private static function counts(array $body): array
    {
        $stats = [
            'bool_count' => 0,
            'nested_count' => 0,
            'term_count' => 0,
            'terms_count' => 0,
            'terms_values' => 0,
            'max_terms_values' => 0,
            'leaf_count' => 0,
            'max_depth' => 0,
        ];
        self::visit($body['query'] ?? null, 1, $stats);
        self::visit($body['post_filter'] ?? null, 1, $stats);
        return $stats;
    }

    /** 列表和单个查询简写具有相同深度，未知查询作为一个叶子处理，避免将业务字段识别成子查询。 */
    private static function visit(mixed $query, int $depth, array &$stats): void
    {
        $query = QueryStructure::read($query);
        if (!$query) {
            return;
        }
        if (array_is_list($query)) {
            foreach ($query as $child) {
                self::visit($child, $depth, $stats);
            }
            return;
        }

        $type = array_key_first($query);
        $options = QueryStructure::read($query[$type]) ?? [];
        $stats['max_depth'] = max($stats['max_depth'], $depth);
        if (in_array($type, ['bool', 'nested', 'term', 'terms'], true)) {
            ++$stats[$type . '_count'];
        }
        $children = QueryStructure::childKeys($type);
        // kNN 自身是向量匹配条件，即使省略预过滤器也要计入子句预算。
        if (!$children || $type === 'knn') {
            ++$stats['leaf_count'];
        }
        foreach ($children as $key) {
            self::visit($options[$key] ?? null, $depth + 1, $stats);
        }
        if ($type === 'function_score') {
            foreach (QueryStructure::read($options['functions'] ?? []) ?? [] as $function) {
                self::visit(QueryStructure::read($function)['filter'] ?? null, $depth + 1, $stats);
            }
        } elseif ($type === 'terms') {
            // 只计算显式列表长度。lookup 指向其他文档，不能将其选项数量算作候选值数。
            foreach ($options as $values) {
                $items = QueryStructure::read($values);
                if ($items !== null && !$values instanceof stdClass && array_is_list($items)) {
                    $length = count($items);
                    $stats['terms_values'] += $length;
                    $stats['max_terms_values'] = max($stats['max_terms_values'], $length);
                }
            }
        }
    }
}
