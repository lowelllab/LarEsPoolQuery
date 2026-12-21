<?php

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;

/** @internal 在发送请求前拒绝会导致条件失效或语义不明确的输入。 */
final class QueryValidator
{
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
    public static function assertShouldSemanticsAreExplicit(array $bool, string $context): void
    {
        if (array_key_exists('minimum_should_match', $bool)) {
            self::assertMinimumShouldMatch($bool['minimum_should_match'], $context);
            return;
        }
        if (empty($bool['should'])) {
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

    /** null 会使混合 bool 退回默认阈值 0。允许显式 0、整数、百分比和递增的条件组合。 */
    public static function assertMinimumShouldMatch(mixed $value, string $context): void
    {
        $spec = is_int($value) || is_string($value) ? trim((string) $value) : '';
        if (self::isMinimumThreshold($spec)) {
            return;
        }

        // 只在校验时消除比较符两侧的空格。保留原始表达式发给 ES。
        $previous = 0;
        $spec = str_replace([' <', '< '], '<', $spec);
        foreach (explode(' ', $spec) as $part) {
            if (!preg_match('/^([0-9]+)<(.+)$/D', $part, $match)
                || (int) $match[1] <= $previous || (int) $match[1] > 2147483647
                || !self::isMinimumThreshold($match[2])) {
                throw new InvalidArgumentException("Invalid minimum_should_match in {$context}.");
            }
            $previous = (int) $match[1];
        }
    }

    private static function isMinimumThreshold(string $value): bool
    {
        if (!preg_match('/^[+-]?[0-9]+%?$/D', $value)) {
            return false;
        }
        $number = (int) $value;
        return str_ends_with($value, '%')
            ? $number >= -100 && $number <= 100
            : $number >= -2147483648 && $number <= 2147483647;
    }

    /**
     * bool 子句只有四种；拼错会直接生成 ES 无法解析的 DSL。
     *
     * @throws InvalidArgumentException
     */
    public static function assertBooleanClause(string $boolean): void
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
    public static function guardListValue(string $field, string $operator, $value, array $queryRule): void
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

    /** 候选列表按值重建，避免稀疏键生成 JSON 对象、迭代器重复键覆盖候选项。 */
    public static function normalizeTerms(string $field, mixed $values): array
    {
        if (!is_iterable($values)) {
            throw new InvalidArgumentException("Terms on field \"{$field}\" require an iterable.");
        }

        $terms = [];
        $lookup = [];
        foreach ($values as $key => $value) {
            if (!is_scalar($value) || (is_float($value) && !is_finite($value))) {
                throw new InvalidArgumentException("Terms on field \"{$field}\" require finite scalar values.");
            }
            $terms[] = $value;
            if (is_string($key) && in_array($key, ['index', 'id', 'path', 'routing'], true)) {
                $lookup[$key] = $value;
            }
        }
        if (!$terms) {
            throw new InvalidArgumentException("Terms on field \"{$field}\" require at least one value.");
        }

        // 保留原生 terms lookup 的对象结构，不能把索引名、文档 ID 等误用为候选值。
        if (!isset($lookup['index']) && !isset($lookup['path'])) {
            return $terms;
        }
        $identifier = static fn (mixed $id): bool => is_int($id) || (is_string($id) && trim($id) !== '');
        if (count($lookup) !== count($terms)
            || !is_string($lookup['index'] ?? null) || trim($lookup['index']) === ''
            || !is_string($lookup['path'] ?? null) || trim($lookup['path']) === ''
            || !$identifier($lookup['id'] ?? null)
            || (isset($lookup['routing']) && !$identifier($lookup['routing']))) {
            throw new InvalidArgumentException("Invalid terms lookup for field \"{$field}\".");
        }
        return $lookup;
    }

    public static function assertRange(string $field, string $operator, mixed $value): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value) !== 2) {
            throw new InvalidArgumentException(
                sprintf('%s on field "%s" requires exactly two values [min, max].', $operator, $field)
            );
        }
    }

    public static function assertDisMax(mixed $field, mixed $value): void
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException(
                sprintf('dis_max on field "%s" requires an array of query options.', $field)
            );
        }
    }
}
