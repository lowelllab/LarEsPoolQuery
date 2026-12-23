<?php

declare(strict_types=1);

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

// 在线结果对照和本地编译计时共用查询输入，避免两组基线随脚本改动而偏离。
function nestedScaleQuery(
    EsClientInterface $client,
    string $index,
    array $values,
    string $mode,
    bool $scoring = false,
    int|string|null $minimum = null,
): QueryBuilder {
    $query = new QueryBuilder($client, $index, [
        'skip_bootstrap' => true,
        'optimization' => ['enabled' => $mode !== 'original', 'merge_nested_terms' => $mode === 'merged'],
    ]);
    $query->orderBy('rank');
    if ($mode === 'explicit') {
        return $query->whereNestedIn('attrs', ['code' => 'C'], 'opt', $values);
    }
    return $query->where(static function (QueryBuilder $group) use ($values, $minimum): void {
        foreach ($values as $value) {
            $group->whereNested('attrs', static fn ($child) => $child
                ->where('code', 'term', 'C')->where('opt', 'term', $value), 'should');
        }
        if ($minimum !== null) {
            $group->minimumShouldMatch($minimum);
        }
    }, boolean: $scoring ? 'must' : 'filter');
}

function nestedScaleShape(QueryBuilder $query, string $mode, int $n, ?int $expandedBytes): array
{
    $stats = $query->queryStats();
    $expanded = $mode === 'original' || $mode === 'expanded';
    if ($stats['nested_count'] !== ($expanded ? $n : 1)
        || $stats['terms_count'] !== ($expanded ? 0 : 1)
        || $stats['terms_values'] !== ($expanded ? 0 : $n)
        || (!$expanded && $stats['optimized_bytes'] >= $expandedBytes)) {
        throw new RuntimeException("Unexpected {$mode} DSL for {$n} candidates.");
    }
    return [
        'bytes' => $stats['optimized_bytes'], 'nested' => $stats['nested_count'],
        'terms_values' => $stats['terms_values'],
    ];
}
