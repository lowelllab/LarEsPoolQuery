<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Support;

/** @internal 标识复合查询中直接容纳子查询的键，避免把业务字段或脚本参数当成 DSL。 */
final class QueryStructure
{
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
