<?php

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Util\EsQueryString;

/** @internal 只根据传入的字段规则和条件生成 DSL，不读取或修改构建器状态。 */
final class QueryCompiler
{
    public static function condition(
        string $field,
        string $operator,
        mixed $value,
        array $rule,
        bool $preserveLikeWhitespace = false,
    ): array {
        if ($value instanceof \Stringable && in_array($operator, ['like', 'not like', 'query_string'], true)) {
            $value = (string) $value;
        }
        switch ($operator) {
            case '=':
                if ($rule['default_operator'] === 'range' && is_array($value) && array_is_list($value)) {
                    $value = QueryValidator::assertRange($field, $operator, $value);
                    return ['range' => [$field => ['gte' => $value[0], 'lte' => $value[1]]]];
                }
                $type = $rule['default_operator'] === 'match' ? 'match' : 'term';
                return self::condition($field, $type, $value, $rule);
            case '!=':
            case '<>':
                // text 的等号是 match，否定时也必须使用同一个正向条件。
                return self::negate(self::condition($field, '=', $value, $rule));
            case '>':
            case '<':
            case '>=':
            case '<=':
                $value = QueryValidator::assertOperand($field, $operator, $value);
                $comparison = ['>' => 'gt', '<' => 'lt', '>=' => 'gte', '<=' => 'lte'][$operator];
                return ['range' => [$field => [$comparison => $value]]];
            case 'like':
            case 'not like':
                // 校验仍拒绝纯空白模式。保留模式下直接转义原值，不能把 "% " 扩大为 "*"。
                $value = (string) QueryValidator::assertOperand($field, $operator, $value);
                $pattern = EsQueryString::escapeWildcard($preserveLikeWhitespace ? $value : trim($value));
                $condition = ['wildcard' => [$field => $pattern]];
                return $operator === 'like' ? $condition : self::negate($condition);
            case 'in':
            case 'not in':
                $condition = ['terms' => [$field => QueryValidator::normalizeTerms($field, $value)]];
                return $operator === 'in' ? $condition : self::negate($condition);
            case 'between':
            case 'not between':
                $value = QueryValidator::assertRange($field, $operator, $value);
                $condition = ['range' => [$field => ['gte' => $value[0], 'lte' => $value[1]]]];
                return $operator === 'between' ? $condition : self::negate($condition);
            case 'term':
            case 'prefix':
            case 'match':
                $value = QueryValidator::assertOperand($field, $operator, $value);
                // 未显式指定 analyzer 时，由 ES 按字段的 search_analyzer 解析 match。
                return [$operator => [$field => $value]];
            case 'match_phrase':
                if (!in_array('match_phrase', $rule['supports'] ?? [], true)) {
                    throw new InvalidArgumentException(sprintf(
                        'Operator "match_phrase" is not supported for field "%s" (mapping type: %s).',
                        $field,
                        $rule['type'] ?? 'unknown'
                    ));
                }
                $value = QueryValidator::assertOperand($field, $operator, $value);
                return ['match_phrase' => [$field => $value]];
            case 'dis_max':
                QueryValidator::assertDisMax($field, $value);
                return ['dis_max' => $value];
            case 'query_string':
            case 'multi_match':
                $value = QueryValidator::assertOperand($field, $operator, $value);
                if (!is_array($value)) {
                    $value = [
                        'query' => $operator === 'query_string' ? EsQueryString::escapeQueryString((string) $value) : $value,
                        'fields' => [$field],
                    ];
                }
                return [$operator => $value];
            default:
                throw new InvalidArgumentException(sprintf('Unsupported operator "%s" on field "%s".', $operator, $field));
        }
    }

    private static function negate(array $condition): array
    {
        return ['bool' => ['must_not' => $condition]];
    }

    public static function normalizeMinimumShouldMatch(array $dsl): array
    {
        $bool = $dsl['query']['bool'] ?? null;
        if (!is_array($bool)) {
            return $dsl;
        }
        $hasShould = !empty($bool['should']);
        $hasMust = !empty($bool['must']);
        $hasFilter = !empty($bool['filter']);
        if (!$hasShould || $hasMust || $hasFilter) {
            return $dsl;
        }
        // must_not 不会使 should 变为可选。提前固定默认阈值，避免子类追加 filter 时改变原组含义。
        // 保留仅 should 时显式 0 强制为 1 的历史规则，带排除条件时尊重显式阈值。
        $msm = $bool['minimum_should_match'] ?? null;
        if ($msm === null || (empty($bool['must_not']) && ($msm === 0 || $msm === '0'))) {
            $dsl['query']['bool']['minimum_should_match'] = 1;
        }
        return $dsl;
    }
}
