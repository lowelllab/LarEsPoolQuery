<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Advanced;

use UnexpectedValueException;

/** @internal HTTP 200 也可能只包含部分结果，不能将其当作完整的一页。 */
final class ResponseGuard
{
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
