<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;
use UnexpectedValueException;

/** @internal _source 只向 ES 请求原始路径，命中后统一投影为顶层字段。 */
final class FieldProjection
{
    /** @return array{list<string>, array<string, string>} */
    public static function parse(array $fields): array
    {
        // 未指定列时不会进入 parse。显式传入的空白名单不能退回 ES 默认的完整 _source。
        if ($fields === []) {
            throw new InvalidArgumentException('select() requires at least one field. Use "*" for all fields.');
        }
        $columns = $aliases = $outputs = $seen = [];
        foreach ($fields as $field) {
            if (!is_string($field) || !preg_match('/^(\S+)(?:\s+(?:as\s+)?(\S+))?$/iD', trim($field), $parts)) {
                throw new InvalidArgumentException('Expected a field name or "field as alias".');
            }
            $path = $parts[1];
            $alias = $parts[2] ?? null;
            if (isset($seen[$path])) {
                if (($aliases[$path] ?? null) !== $alias) {
                    throw new InvalidArgumentException("Conflicting projections for field {$path}.");
                }
                continue;
            }
            $seen[$path] = true;
            $columns[] = $path;
            if ($alias === null) {
                // 多个未改名的子字段可以共享同一父对象。
                $outputs[explode('.', $path, 2)[0]] = true;
                continue;
            }
            if (strpbrk($path, '*?') !== false || in_array('', explode('.', $path), true)
                || strpbrk($alias, '.*?') !== false || in_array($alias, ['_id', '_sort'], true)
                || strcasecmp($alias, 'as') === 0) {
                throw new InvalidArgumentException("Invalid projection for field {$path}.");
            }
            $aliases[$path] = $alias;
        }
        foreach ($aliases as $alias) {
            if (isset($outputs[$alias])) {
                throw new InvalidArgumentException("Duplicate projected key {$alias}.");
            }
            $outputs[$alias] = true;
        }
        if ($aliases) {
            foreach ($columns as $path) {
                $ancestor = $path;
                while (($dot = strrpos($ancestor, '.')) !== false) {
                    $ancestor = substr($ancestor, 0, $dot);
                    if (isset($aliases[$ancestor]) || (isset($seen[$ancestor]) && isset($aliases[$path]))) {
                        throw new InvalidArgumentException("Overlapping projections for field {$path}.");
                    }
                }
            }
        }
        return [$columns, $aliases];
    }

    public static function apply(array $source, array $aliases): array
    {
        $result = [];
        foreach ($aliases as $path => $alias) {
            if (str_contains((string) $path, '.')) {
                [$found, $value] = self::extract($source, (string) $path);
                if ($found) {
                    $result[$alias] = $value;
                }
            }
        }
        foreach ($source as $field => $value) {
            $key = $aliases[$field] ?? $field;
            // 通配符或自定义请求返回的额外字段只能在读到文档时检查。
            if (array_key_exists($key, $result)) {
                throw new UnexpectedValueException("Projected key {$key} conflicts with another field.");
            }
            $result[$key] = $value;
        }
        return $result;
    }

    /** 从对象或对象数组取出一个路径。保留显式 null、数组次序和兄弟字段。 */
    private static function extract(array &$source, string $path): array
    {
        if (array_key_exists($path, $source)) {
            $value = $source[$path];
            unset($source[$path]);
            return [true, $value];
        }
        if (array_is_list($source)) {
            $values = [];
            foreach ($source as $index => $item) {
                if (is_array($item)) {
                    [$found, $value] = self::extract($source[$index], $path);
                    if ($found) {
                        $values[] = $value;
                    }
                }
            }
            if ($values && !array_filter($source, static fn ($item) => $item !== [])) {
                $source = [];
            }
            return [(bool) $values, $values];
        }
        $parts = explode('.', $path, 2);
        if (!isset($parts[1]) || !is_array($source[$parts[0]] ?? null)) {
            return [false, null];
        }
        $root = $parts[0];
        [$found, $value] = self::extract($source[$root], $parts[1]);
        if ($found && !$source[$root]) {
            unset($source[$root]);
        }
        return [$found, $value];
    }
}
