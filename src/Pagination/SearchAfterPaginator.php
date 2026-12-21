<?php

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** @internal 普通分页与游标分页共用的窗口、游标和链接处理。 */
final class SearchAfterPaginator
{
    public static function lastSort(Collection $items): ?array
    {
        $last = $items->last();
        if (!is_array($last)) {
            return null;
        }
        // 命中记录的 _sort 为 null 时没有游标，sort 可能只是业务字段。
        $cursor = array_key_exists('_sort', $last) ? $last['_sort'] : ($last['sort'] ?? null);
        return is_array($cursor) ? $cursor : null;
    }

    public static function cursor(mixed $value): array
    {
        // 保持对象与 JSON 列表的区别，防止 {"0": 1} 被当作有效游标。
        $cursor = is_string($value) ? json_decode($value, false, 512, JSON_BIGINT_AS_STRING) : $value;
        if (!is_array($cursor) || !$cursor || !array_is_list($cursor)) {
            throw new InvalidArgumentException('last_sort / search_after must be a non-empty list.');
        }
        foreach ($cursor as $entry) {
            if ((!is_scalar($entry) && $entry !== null) || (is_float($entry) && !is_finite($entry))) {
                throw new InvalidArgumentException('Invalid last_sort / search_after value.');
            }
        }
        return $cursor;
    }

    public static function apply(array $params, int $offset, int $limit, ?array $after): array
    {
        if ($offset < 0 || $limit < 0) {
            throw new InvalidArgumentException('skip() and take() must be non-negative.');
        }
        if ($after === null) {
            if ($limit > 0 || $offset > 0) {
                $params['size'] = $limit ?: 10;
                $params['from'] = $offset;
            }
            return $params;
        }
        if ($limit === 0 || $offset !== 0) {
            throw new InvalidArgumentException('search_after requires take()/size > 0 and no skip().');
        }
        $sort = $params['body']['sort'] ?? [];
        if (!$sort) {
            throw new InvalidArgumentException('search_after requires an explicit sort.');
        }
        if (count($after) !== self::sortWidth($sort)) {
            throw new InvalidArgumentException('search_after requires one value per sort field.');
        }
        $params['size'] = $limit;
        $params['body']['search_after'] = $after;
        unset($params['from']);
        return $params;
    }

    public static function sortWidth(array $sort): int
    {
        $width = 0;
        foreach ($sort as $entry) {
            $width += is_array($entry) ? count($entry) : 1;
        }
        return $width;
    }

    /** HTTP 查询参数可以是数字字符串，但不得将数组、布尔值等强制转为页码。 */
    public static function positiveInt(mixed $value, string $name): int
    {
        if ((!is_int($value) && !is_string($value)) || !filter_var($value, FILTER_VALIDATE_INT)
            || (int) $value < 1) {
            throw new InvalidArgumentException("{$name} must be a positive integer.");
        }
        return (int) $value;
    }

    /** @return array{int, int} 实际使用的页码和页大小 */
    public static function window(
        int $page,
        int $perPage,
        bool $hasCursor,
        int $maxWindow,
        bool $throw,
        string $index,
    ): array {
        if ($perPage < 1 || $maxWindow < 1 || $page < 1) {
            throw new InvalidArgumentException('page, perPage and max_result_window must be positive.');
        }

        // search_after 不发送 from，页码仅用于展示。
        if ($perPage > $maxWindow || (!$hasCursor && $page > intdiv($maxWindow, $perPage))) {
            $message = sprintf(
                'Requested page %d exceeds max_result_window (%d); use search_after for deep pagination.',
                $page,
                $maxWindow
            );
            if ($throw) {
                throw new RuntimeException($message, 500);
            }
            try {
                Log::warning($message, ['index' => $index, 'per_page' => $perPage]);
            } catch (Throwable) {
                // 日志不可用时仍要按配置限制窗口。
            }
            $perPage = min($perPage, $maxWindow);
            if (!$hasCursor) {
                $page = min($page, intdiv($maxWindow, $perPage));
            }
        }

        return [$page, $perPage];
    }

    public static function make(
        Collection $items,
        int $total,
        int $perPage,
        int $page,
        ?array $lastSort,
        ?bool $canAdvance = null,
    ): LengthAwarePaginator {
        $paginator = new ResultPaginator($items, $total, $perPage, $page, [
            'path' => request()->url(),
            'query' => request()->query(),
        ]);
        $paginator->last_sort = $lastSort;
        if ($canAdvance !== null) {
            $paginator->forwardOnly($canAdvance ? [
                'last_sort' => json_encode($lastSort, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            ] : [], $canAdvance);
        }
        return $paginator;
    }
}
