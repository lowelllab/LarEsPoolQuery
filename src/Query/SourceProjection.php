<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;
use stdClass;

/** @internal 在宿主完成请求改写后合并所有 _source 约束，搜索端只使用正文。 */
final class SourceProjection
{
    public static function normalize(array $params, array $selected): array
    {
        // 保留 buildParams() 扩展点的旧输入。只有父类生成的列列表按字面字段名解释。
        $custom = array_key_exists('_source', $params) && (!$selected || $params['_source'] !== $selected);
        $outer = $params['_source'] ?? null;
        unset($params['_source']);
        if (!$custom && !array_key_exists('_source', $params['body'])
            && !array_key_exists('_source_includes', $params) && !array_key_exists('_source_excludes', $params)) {
            if ($selected) {
                $params['body']['_source'] = $selected;
            }
            return $params;
        }

        // null 表示尚未限制字段，空交集必须关闭 _source，不能发给 ES 一个空的 includes。
        $includes = $selected ?: null;
        $excludes = [];
        if (array_key_exists('_source', $params['body'])) {
            self::restrict($params['body']['_source'], $includes, $excludes);
        }
        if ($custom) {
            if (is_string($outer) || (is_array($outer) && array_is_list($outer))) {
                $fields = self::urlFields($outer);
                $outer = match ($fields) {
                    ['true'] => true,
                    ['false'] => false,
                    default => $fields,
                };
            }
            self::restrict($outer, $includes, $excludes);
        }
        foreach (['includes', 'excludes'] as $option) {
            $key = '_source_' . $option;
            if (array_key_exists($key, $params)) {
                self::restrict([$option => self::urlFields($params[$key])], $includes, $excludes);
                unset($params[$key]);
            }
        }
        if ($includes === []) {
            $params['body']['_source'] = false;
        } elseif ($excludes) {
            $filter = ['excludes' => array_values(array_unique($excludes))];
            if ($includes !== null) {
                $filter['includes'] = $includes;
            }
            $params['body']['_source'] = $filter;
        } else {
            $params['body']['_source'] = $includes ?? true;
        }
        return $params;
    }

    /** SDK 会把 URL 参数中的数组拼为逗号列表。正文数组和 select() 不经过这一步。 */
    private static function urlFields(mixed $value): array
    {
        if (is_string($value)) {
            return explode(',', $value);
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Expected a URL field list in _source.');
        }
        $fields = [];
        foreach ($value as $field) {
            if (!is_string($field)) {
                throw new InvalidArgumentException('Expected string field names in _source.');
            }
            array_push($fields, ...explode(',', $field));
        }
        return $fields;
    }

    private static function restrict(mixed $source, ?array &$includes, array &$excludes): void
    {
        if (is_bool($source)) {
            if (!$source) {
                $includes = [];
            }
            return;
        }
        if ($source instanceof stdClass) {
            $source = (array) $source;
        }
        if (is_string($source) || (is_array($source) && array_is_list($source))) {
            $source = ['includes' => $source];
        }
        if (!is_array($source)) {
            throw new InvalidArgumentException('Invalid _source projection.');
        }
        foreach ($source as $key => $fields) {
            $fields = is_string($fields) ? [$fields] : $fields;
            if (!is_array($fields) || !array_is_list($fields)) {
                throw new InvalidArgumentException('Expected a field list in _source.');
            }
            foreach ($fields as $field) {
                if (!is_string($field) || trim($field) === '') {
                    throw new InvalidArgumentException('Expected non-empty field names in _source.');
                }
            }
            if ($key === 'includes' || $key === 'include') {
                $includes = self::intersect($includes, $fields);
            } elseif ($key === 'excludes' || $key === 'exclude') {
                $excludes = array_merge($excludes, $fields);
            } else {
                throw new InvalidArgumentException('Unknown _source filter option.');
            }
        }
    }

    private static function intersect(?array $left, array $right): array
    {
        if ($left === null || in_array('*', $left, true)) {
            return $right;
        }
        if (!$left || !$right) {
            return [];
        }
        if ($left === $right || in_array('*', $right, true)) {
            return $left;
        }
        // 对象字段与其子路径取更窄的子路径。不用 PHP 通配符近似 ES 的匹配语义。
        $result = [];
        foreach ([[$left, $right], [$right, $left]] as [$fields, $allowed]) {
            $lookup = array_fill_keys($allowed, true);
            foreach ($fields as $field) {
                if (strpbrk($field, '*?') !== false) {
                    throw new InvalidArgumentException('Cannot safely intersect wildcard _source filters.');
                }
                $path = $field;
                while (!isset($lookup[$path])) {
                    $dot = strrpos($path, '.');
                    if ($dot === false) {
                        continue 2;
                    }
                    $path = substr($path, 0, $dot);
                }
                $result[$field] = $field;
            }
        }
        return array_values($result);
    }
}
