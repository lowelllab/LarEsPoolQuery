<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Support;

/** @internal 管理器和请求观测共用的最小确认条件，不读取错误消息或文档内容。 */
final class WriteResponse
{
    public static function acknowledged(array $response): bool
    {
        return ($response['acknowledged'] ?? null) === true;
    }

    public static function shardsReady(array $response): bool
    {
        return !array_key_exists('shards_acknowledged', $response) || $response['shards_acknowledged'] === true;
    }

    public static function aliases(array $response): bool
    {
        return self::acknowledged($response) && (!array_key_exists('errors', $response) || $response['errors'] === false);
    }

    public static function refreshed(array $response): bool
    {
        return ($response['_shards']['failed'] ?? null) === 0;
    }

    public static function document(string $action, array $response): bool
    {
        return !in_array(WriteEffects::outcome($action, $response), ['failed', 'unknown'], true);
    }

    public static function byQuery(array $response, string $counter): bool
    {
        return is_int($response[$counter] ?? null) && $response[$counter] >= 0
            && ($response['timed_out'] ?? null) === false && ($response['failures'] ?? null) === [];
    }
}
