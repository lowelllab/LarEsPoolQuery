<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use Lowell\EsQueryBuilder\Support\QueryStructure;
use stdClass;

/** @internal 按最终查询识别额外的索引依赖。无法保证依赖完整时，搜索与计数一起回源。 */
final class QueryDependencies
{
    private const DYNAMIC_BODY = ['runtime_mappings' => 1, 'knn' => 1, 'retriever' => 1, 'rescore' => 1, 'pit' => 1];
    private const DYNAMIC_SCORE = ['random_score' => 1, 'script_score' => 1, 'gauss' => 1, 'exp' => 1, 'linear' => 1];

    /** @var array<string|int, string> 保持纯数字索引名的字符串类型。 */
    private array $indices = [];
    private bool $strict = false;

    /** @return array{indices: list<string>, bypass: 'dynamic_index'|'relative_time'|'dynamic_query'|null} */
    public static function analyze(array $requests, bool $strict = false): array
    {
        $dependencies = new self();
        $dependencies->strict = $strict;
        foreach ($requests as $params) {
            $reason = $dependencies->request($params);
            if ($reason !== null) {
                return ['indices' => [], 'bypass' => $reason];
            }
        }
        return ['indices' => array_values($dependencies->indices), 'bypass' => null];
    }

    private function request(array $params): ?string
    {
        $target = $params['index'] ?? null;
        if (is_array($target) && count($target) === 1) {
            $target = reset($target);
        }
        if (!self::singleIndex($target)) {
            return 'dynamic_index';
        }
        $body = $params['body'] ?? [];
        if (!is_array($body) || isset($params['source']) || array_intersect_key($body, self::DYNAMIC_BODY)) {
            return 'dynamic_query';
        }
        if (isset($params['q']) && ($reason = self::valueBypass($params['q'], true)) !== null) {
            return $reason;
        }
        foreach ((array) ($body['script_fields'] ?? []) as $field) {
            // 保留普通内联投影。存储脚本内容可能独立变更，不访问脚本参数里的业务数据。
            $script = ((array) $field)['script'] ?? null;
            $source = is_string($script) ? $script : ((array) $script)['source'] ?? null;
            if (!is_string($source)
                || preg_match('/\b(?:now|currentTimeMillis|nanoTime|random\w*|Date)\s*\(/i', $source)) {
                return 'dynamic_query';
            }
        }
        foreach ((array) ($body['sort'] ?? []) as $key => $value) {
            $sort = is_int($key) ? (array) $value : [$key => $value];
            foreach ($sort as $field => $options) {
                $options = (array) $options;
                if ($field === '_script' || isset($options['nested']) || isset($options['nested_filter'])) {
                    return 'dynamic_query';
                }
                if ($this->strict && self::valueBypass($options['missing'] ?? null) !== null) {
                    return 'relative_time';
                }
            }
        }
        return $this->query($body['query'] ?? null) ?? $this->query($body['post_filter'] ?? null);
    }

    /** @phpstan-assert-if-true string $target */
    public static function singleIndex(mixed $target): bool
    {
        // 包括 _all、排除项、远程集群、日期数学表达式和多目标请求。
        return is_string($target) && $target !== '' && !str_contains('_+-', $target[0])
            && preg_match('/[\s*?,:<>%{}]/', $target) === 0;
    }

    /** 原生 dis_max 和 buildParams 追加的条件不经过构建器校验。避免主动执行宿主的序列化器。 */
    private static function valueBypass(mixed $value, bool $queryString = false): ?string
    {
        if (is_object($value)) {
            if (!$value instanceof \BackedEnum || $value instanceof \JsonSerializable) {
                return 'dynamic_query';
            }
            $value = $value->value;
        }
        if (!is_string($value)) {
            return null;
        }
        if ($queryString) {
            // 区分 "buy now"、"now:blue" 和 "expires:[now-1d TO now]"。
            return preg_match(
                '/(?:(?:[:\[{(<>=]|\bTO)\s*"?now\b|(?<!\w)now[+\/-]|^\s*"?now"?\s*$)/i', str_replace('\\', '', $value)
            ) === 1 ? 'relative_time' : null;
        }
        // date 字段的 term、match 和 terms 候选也能解析 now/d。只检查完整的值。
        return str_starts_with($value, 'now')
            && preg_match('/^now(?:[+\/-]\d*[yMwdhHms])*$/D', $value) === 1 ? 'relative_time' : null;
    }

    private function terms(array $options): ?string
    {
        foreach ($options as $values) {
            if (is_scalar($values)) {
                continue; // boost 和 _name
            }
            if (is_array($values) && array_is_list($values)) {
                foreach ($values as $value) {
                    if (($reason = self::valueBypass($value)) !== null) {
                        return $reason;
                    }
                }
                continue;
            }
            $index = ((array) $values)['index'] ?? null;
            if (!self::singleIndex($index)) {
                return 'dynamic_index';
            }
            $this->indices[$index] = $index;
        }
        return null;
    }

    /** 仅在 DSL 子句位置递归，避免把用户的字段名、脚本参数或候选列表当成查询。 */
    private function query(mixed $query, int $depth = 0): ?string
    {
        if ($query === null) {
            return null;
        }
        if ($query instanceof stdClass) {
            $query = (array) $query;
        }
        if (!is_array($query) || $depth > 128) {
            return 'dynamic_query';
        }
        if (array_is_list($query)) {
            foreach ($query as $child) {
                $reason = $this->query($child, $depth + 1);
                if ($reason !== null) {
                    return $reason;
                }
            }
            return null;
        }
        $type = array_key_first($query);
        $options = (array) $query[$type];
        // 可遍历 knn.filter，但向量来源可能依赖独立的推理端点，仍需绕过缓存和严格导出。
        if (count($query) !== 1 || $type === 'script_score' || $type === 'knn') {
            return 'dynamic_query';
        }
        // inner_hits 有独立脚本、排序与字段选项，严格导出不接受未经检查的子请求。
        if ($this->strict && in_array($type, ['nested', 'has_child', 'has_parent'], true)
            && isset($options['inner_hits'])) {
            return 'dynamic_query';
        }
        if ($type === 'terms') {
            return $this->terms($options);
        }
        if (in_array($type, ['term', 'match', 'match_phrase', 'match_phrase_prefix', 'match_bool_prefix'], true)) {
            $value = reset($options);
            if (is_array($value) || $value instanceof stdClass) {
                $value = ((array) $value)[$type === 'term' ? 'value' : 'query'] ?? null;
            }
            return self::valueBypass($value);
        }
        if ($type === 'multi_match' || $type === 'combined_fields') {
            return self::valueBypass($options['query'] ?? null);
        }
        if ($type === 'range' || $type === 'distance_feature') {
            foreach ($type === 'range' ? $options : [$options] as $range) {
                $range = (array) $range;
                foreach (['gt', 'gte', 'lt', 'lte', 'from', 'to', 'origin'] as $key) {
                    if (($reason = self::valueBypass($range[$key] ?? null)) !== null) {
                        return $reason;
                    }
                }
            }
            return null;
        }
        if ($type === 'query_string' || $type === 'simple_query_string') {
            if ($this->strict && is_string($options['query'] ?? null)
                && preg_match('/\bnow\b/i', str_replace('\\', '', $options['query']))) {
                return 'relative_time';
            }
            return self::valueBypass($options['query'] ?? null, true);
        }
        if (in_array($type, [
            'exists', 'ids', 'prefix', 'wildcard', 'regexp', 'fuzzy', 'match_all', 'match_none',
            'geo_distance', 'geo_bounding_box', 'geo_polygon',
        ], true)) {
            return null;
        }

        $children = QueryStructure::childKeys($type);
        if (!$children) {
            return 'dynamic_query';
        }
        if ($type === 'function_score') {
            foreach ([$options, ...(array) ($options['functions'] ?? [])] as $function) {
                $function = (array) $function;
                // 日期衰减函数省略 origin 时可能隐式使用 now。
                if (array_intersect_key($function, self::DYNAMIC_SCORE)) {
                    return 'dynamic_query';
                }
                $reason = $this->query($function['filter'] ?? null, $depth + 1);
                if ($reason !== null) {
                    return $reason;
                }
            }
        }
        foreach ($children as $key) {
            $reason = $this->query($options[$key] ?? null, $depth + 1);
            if ($reason !== null) {
                return $reason;
            }
        }
        return null;
    }
}
