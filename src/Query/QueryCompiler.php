<?php

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Util\EsQueryString;

/** @internal 只根据传入的字段规则和条件生成 DSL，不读取或修改构建器状态。 */
final class QueryCompiler
{
    public static function condition(string $field, string $operator, mixed $value, array $rule): array
    {
        switch ($operator) {
            case '=':
                if ($rule['default_operator'] === 'match') {
                    return ['match' => [$field => $value]];
                }
                if ($rule['default_operator'] === 'range' && is_array($value) && count($value) === 2) {
                    QueryValidator::assertRange($field, $operator, $value);
                    return ['range' => [$field => ['gte' => $value[0], 'lte' => $value[1]]]];
                }
                return ['term' => [$field => $value]];
            case '!=':
            case '<>':
                return self::negate(['term' => [$field => $value]]);
            case '>':
            case '<':
            case '>=':
            case '<=':
                $comparison = ['>' => 'gt', '<' => 'lt', '>=' => 'gte', '<=' => 'lte'][$operator];
                return ['range' => [$field => [$comparison => $value]]];
            case 'like':
            case 'not like':
                $pattern = EsQueryString::escapeWildcard(trim((string) $value), true);
                $condition = ['wildcard' => [$field => $pattern]];
                return $operator === 'like' ? $condition : self::negate($condition);
            case 'in':
            case 'not in':
                $values = is_array($value) ? $value : iterator_to_array($value);
                $condition = ['terms' => [$field => $values]];
                return $operator === 'in' ? $condition : self::negate($condition);
            case 'between':
            case 'not between':
                QueryValidator::assertRange($field, $operator, $value);
                $condition = ['range' => [$field => ['gte' => $value[0], 'lte' => $value[1]]]];
                return $operator === 'between' ? $condition : self::negate($condition);
            case 'term':
            case 'prefix':
                return [$operator => [$field => $value]];
            case 'match':
                if (!is_array($value) && $rule['default_operator'] === 'match' && isset($rule['analyzer'])) {
                    $value = ['query' => $value, 'analyzer' => $rule['analyzer']];
                }
                return ['match' => [$field => $value]];
            case 'match_phrase':
                if (!in_array('match_phrase', $rule['supports'] ?? [], true)) {
                    throw new InvalidArgumentException(sprintf(
                        'Operator "match_phrase" is not supported for field "%s" (mapping type: %s).',
                        $field,
                        $rule['type'] ?? 'unknown'
                    ));
                }
                return ['match_phrase' => [$field => $value]];
            case 'dis_max':
                QueryValidator::assertDisMax($field, $value);
                return ['dis_max' => $value];
            case 'query_string':
            case 'multi_match':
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
        $hasMustNot = !empty($bool['must_not']);
        if (!$hasShould || $hasMust || $hasFilter || $hasMustNot) {
            return $dsl;
        }
        $msm = $bool['minimum_should_match'] ?? null;
        if ($msm === null || $msm === 0 || $msm === '0') {
            $dsl['query']['bool']['minimum_should_match'] = 1;
        }
        return $dsl;
    }
}
