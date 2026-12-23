<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Support;

use Illuminate\Support\Collection;
use stdClass;

/** @internal 标识复合查询中直接容纳子查询的键，避免把业务字段或脚本参数当成 DSL。 */
final class QueryStructure
{
    /** 仅读取已知容器的一层。强转 Collection 会读到内部属性，调用 toArray 则可能执行用户代码。 */
    public static function read(mixed $node): ?array
    {
        if (is_array($node)) {
            return $node;
        }
        if (!is_object($node)) {
            return null;
        }
        return match ($node::class) {
            stdClass::class => (array) $node,
            Collection::class => $node->all(),
            default => null,
        };
    }

    /** @return list<string> */
    public static function childKeys(string|int $type): array
    {
        return match ($type) {
            'bool' => ['must', 'filter', 'should', 'must_not'],
            'nested', 'has_parent', 'has_child', 'script_score', 'function_score' => ['query'],
            'constant_score', 'knn' => ['filter'],
            'dis_max' => ['queries'],
            'boosting' => ['positive', 'negative'],
            'pinned' => ['organic'],
            default => [],
        };
    }
}
