<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Query\Optimization;

use Lowell\EsQueryBuilder\Query\QueryValidator;

/** @internal 仅沿已知查询边界处理副本，字段值、脚本和聚合中的同名键均不参与改写。 */
final class DslOptimizer
{
    private const CLAUSES = ['must', 'filter', 'should', 'must_not'];

    private function __construct(
        private readonly bool $removeEmpty,
        private readonly bool $deduplicate,
        private readonly bool $simplify,
        private readonly bool $mergeTerms,
        private readonly bool $mergeNestedTerms,
    ) {
    }

    public static function optimize(array $body, array $options = [], bool $prepared = false): array
    {
        if (!filter_var($options['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            return $body;
        }
        if (!$prepared) {
            $body = QueryValidator::normalizeBody($body, validate: false);
        }

        $optimizer = new self(
            filter_var($options['remove_empty_clauses'] ?? true, FILTER_VALIDATE_BOOLEAN),
            filter_var($options['deduplicate_filters'] ?? true, FILTER_VALIDATE_BOOLEAN),
            filter_var($options['simplify_bool'] ?? true, FILTER_VALIDATE_BOOLEAN),
            filter_var($options['merge_exact_terms'] ?? false, FILTER_VALIDATE_BOOLEAN),
            filter_var($options['merge_nested_terms'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
        foreach (['query', 'post_filter'] as $key) {
            if (is_array($body[$key] ?? null)) {
                $body[$key] = $optimizer->query($body[$key], $key === 'post_filter');
            }
        }
        return $body;
    }

    private function query(array $query, bool $filter, bool $canUnwrap = false): array
    {
        if (count($query) !== 1) {
            return $query;
        }
        $nested = $query['nested'] ?? null;
        if (is_array($nested) && is_array($nested['query'] ?? null)
            && !array_diff(array_keys($nested), ['path', 'query', 'score_mode', 'ignore_unmapped'])) {
            // 保留每个子文档的作用域。inner_hits、命名查询及其他扩展不进入此分支。
            $query['nested']['query'] = $this->query($nested['query'], $filter);
            return $query;
        }

        $bool = $query['bool'] ?? null;
        if (!is_array($bool) || array_diff(array_keys($bool), [...self::CLAUSES, 'minimum_should_match'])) {
            return $query;
        }
        $active = [];
        foreach (self::CLAUSES as $clause) {
            if (!array_key_exists($clause, $bool)) {
                continue;
            }
            if ($bool[$clause] === []) {
                if ($this->removeEmpty) {
                    unset($bool[$clause]);
                }
                continue;
            }
            $active[] = $clause;
        }
        if (!$active) {
            // 空 bool 清理后会被 PHP 序列化为 []，保留原本的空查询形态。
            return $query;
        }

        $explicitMinimum = array_key_exists('minimum_should_match', $bool);
        $canMerge = $filter && ($this->mergeTerms || $this->mergeNestedTerms)
            && is_array($bool['should'] ?? null) && !in_array('must_not', $active, true)
            && ($explicitMinimum ? in_array($bool['minimum_should_match'], [1, '1'], true) : $active === ['should']);
        if ($canMerge && $this->mergeNestedTerms) {
            // 优先检查原始分支，避免对大量重复 nested 递归分配副本。
            $bool['should'] = NestedTermsMerger::merge($bool['should']);
        }

        foreach ($active as $clause) {
            if ($clause === 'must_not' || !is_array($bool[$clause])) {
                continue;
            }
            $children = $bool[$clause];
            $childFilter = $filter || $clause === 'filter';
            if (!array_is_list($children)) {
                $bool[$clause] = $this->query($children, $childFilter, true);
                continue;
            }
            foreach ($children as $i => $child) {
                if (is_array($child)) {
                    $children[$i] = $this->query($child, $childFilter, true);
                }
            }
            $bool[$clause] = $this->deduplicate && $clause === 'filter' && count($children) > 1
                ? self::uniqueFilters($children)
                : $children;
        }
        if ($canMerge && $this->mergeTerms) {
            $bool['should'] = self::mergeShould($bool['should']);
        }

        // 解包计分上下文的 filter 会引入分值。仅 must 或已处于过滤上下文的 filter 透明。
        if ($canUnwrap && $this->simplify && !$explicitMinimum
            && ($active === ['must'] || ($filter && $active === ['filter']))) {
            $only = $bool[$active[0]];
            if (is_array($only) && count($only) === 1 && is_array($only[0] ?? null)) {
                return $only[0];
            }
        }
        return ['bool' => $bool];
    }

    /** 只对无选项的确定性叶子条件去重。保留顺序并区分 0、false 和字符串 "0"。 */
    private static function uniqueFilters(array $children): array
    {
        $seen = [];
        foreach ($children as $i => $child) {
            if (!is_array($child) || !self::plainFilter($child)) {
                continue;
            }
            $key = serialize($child);
            if (isset($seen[$key])) {
                unset($children[$i]);
            }
            $seen[$key] = true;
        }
        return array_values($children);
    }

    private static function plainFilter(array $child): bool
    {
        if (count($child) !== 1) {
            return false;
        }
        $type = array_key_first($child);
        $fields = $child[$type];
        if (!is_array($fields) || count($fields) !== 1) {
            return false;
        }
        $value = $fields[array_key_first($fields)];
        return match ($type) {
            'term' => is_scalar($value),
            'exists' => is_string($fields['field'] ?? null),
            'terms' => is_array($value) && array_is_list($value) && self::allScalar($value),
            'range' => is_array($value) && !array_diff(array_keys($value), ['gt', 'gte', 'lt', 'lte'])
                && self::allScalar($value),
            default => false,
        };
    }

    private static function allScalar(array $values): bool
    {
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                return false;
            }
        }
        return true;
    }

    /** 整组都必须是同字段的短格式 term。拒绝部分合并，以免改变 should 命中计数。 */
    private static function mergeShould(array $children): array
    {
        if (!array_is_list($children) || count($children) < 2 || count($children) > 65536) {
            return $children;
        }
        $field = null;
        $values = [];
        foreach ($children as $child) {
            if (!is_array($child) || !isset($child['term']) || !self::plainFilter($child)) {
                return $children;
            }
            $name = array_key_first($child['term']);
            if (!is_string($name) || in_array($name, ['_name', 'boost'], true)
                || ($field !== null && $field !== $name)) {
                return $children;
            }
            $field = $name;
            $value = $child['term'][$field];
            $values[serialize($value)] = $value;
        }
        return [['terms' => [$field => array_values($values)]]];
    }
}
