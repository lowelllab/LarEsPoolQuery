<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Query\Optimization;

/** @internal 仅处理已经确认不计分、命中任一分支即可的 should 列表。 */
final class NestedTermsMerger
{
    /** 固定首个分支，逐个比较其余分支。只允许一个字段的值变化，不做两两分组。 */
    public static function merge(array $children): array
    {
        $count = count($children);
        if ($count < 2 || $count > 65536 || !array_is_list($children)) {
            return $children;
        }
        $first = self::inspect($children[0]);
        if ($first === null) {
            return $children;
        }
        $candidate = null;
        $values = [];
        for ($i = 1; $i < $count; ++$i) {
            $branch = self::inspect($children[$i]);
            if ($branch === null || $branch['path'] !== $first['path'] || $branch['direct'] !== $first['direct']
                || $branch['slots'] !== $first['slots']) {
                return $children;
            }
            foreach ($branch['values'] as $field => $value) {
                $original = $first['values'][$field];
                // 浮点字段的正负零可能匹配不同文档，PHP 的严格相等无法区分它们。
                if ($value === $original && ($value !== 0.0 || serialize($value) === serialize($original))) {
                    continue;
                }
                if ($candidate === null) {
                    $candidate = $field;
                    $values[serialize($original)] = $original;
                } elseif ($field !== $candidate) {
                    return $children;
                }
                $values[serialize($value)] = $value;
            }
        }
        if ($candidate === null) {
            return $children;
        }

        // 只替换原位置上的候选条件，所有固定条件仍由同一个子文档满足。
        $query = ['terms' => [$candidate => array_values($values)]];
        if (!$first['direct']) {
            [$clause, $offset] = $first['slots'][$candidate];
            $bool = $children[0]['nested']['query']['bool'];
            $leaves = array_replace($bool[$clause], [$offset => $query]);
            $query = ['bool' => array_replace($bool, [$clause => $leaves])];
        }
        return [['nested' => ['path' => $first['path'], 'query' => $query]]];
    }

    /** @return array{path:string,direct:bool,slots:array<string,array{string,int}>,values:array<string,scalar>}|null */
    private static function inspect(mixed $child): ?array
    {
        if (!is_array($child) || count($child) !== 1 || !is_array($child['nested'] ?? null)) {
            return null;
        }
        $nested = $child['nested'];
        $path = $nested['path'] ?? null;
        $query = $nested['query'] ?? null;
        // 排除 inner_hits、boost、_name 及其他附加选项。
        if (count($nested) !== 2 || !is_string($path) || trim($path) === ''
            || !is_array($query) || count($query) !== 1) {
            return null;
        }
        $direct = isset($query['term']);
        $bool = $direct ? ['must' => [$query]] : ($query['bool'] ?? null);
        if (!is_array($bool)) {
            return null;
        }
        $slots = $values = [];
        foreach ($bool as $clause => $leaves) {
            // 构建器的空 should 和 must_not 尚未清理。
            if ($leaves === [] && ($clause === 'should' || $clause === 'must_not')) {
                continue;
            }
            if (($clause !== 'must' && $clause !== 'filter') || !is_array($leaves) || !array_is_list($leaves)) {
                return null;
            }
            foreach ($leaves as $offset => $leaf) {
                if (!is_array($leaf) || count($leaf) !== 1 || !is_array($leaf['term'] ?? null)
                    || count($leaf['term']) !== 1) {
                    return null;
                }
                $field = array_key_first($leaf['term']);
                $value = $leaf['term'][$field];
                if (!is_string($field) || !str_starts_with($field, $path . '.') || $field === $path . '.'
                    || isset($slots[$field]) || !is_scalar($value) || (is_float($value) && !is_finite($value))) {
                    return null;
                }
                $slots[$field] = [$clause, $offset];
                $values[$field] = $value;
            }
        }
        return $slots ? compact('path', 'direct', 'slots', 'values') : null;
    }
}
