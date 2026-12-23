<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Advanced;

use UnexpectedValueException;

/** @internal HTTP 200 也可能只包含部分结果，不能将其当作完整的一页。 */
final class ResponseGuard
{
    /** 分页、严格遍历和唯一查找都不能把未知总数或下界当作精确命中数。 */
    public static function exactTotal(array $response, string $operation): int
    {
        $total = $response['hits']['total'] ?? null;
        if (is_array($total) && ($total['relation'] ?? null) === 'eq') {
            $total = $total['value'] ?? null;
        }
        if (!is_int($total) || $total < 0) {
            throw new UnexpectedValueException("{$operation} requires an exact total hit count.");
        }
        return $total;
    }

    public static function assertComplete(array $response): void
    {
        if (self::isIncomplete($response)) {
            throw new UnexpectedValueException('Elasticsearch returned incomplete query results.');
        }
    }

    public static function isIncomplete(array $response): bool
    {
        $clusters = $response['_clusters'] ?? [];
        return isset($response['error']) || !empty($response['is_partial']) || !empty($response['is_running'])
            || !empty($response['timed_out']) || !empty($response['terminated_early'])
            || ($response['_shards']['failed'] ?? 0) !== 0 || !empty($response['_shards']['failures'])
            || !empty($clusters['failed']) || !empty($clusters['partial'])
            || !empty($clusters['skipped']) || !empty($clusters['running']);
    }
}
