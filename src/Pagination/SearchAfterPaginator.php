<?php

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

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

    public static function cursor(mixed $value): ?array
    {
        if (empty($value)) {
            return null;
        }
        $cursor = is_string($value) ? json_decode($value, true) : $value;
        if (is_array($cursor)) {
            return $cursor;
        }
        Log::warning('Invalid last_sort value', ['last_sort' => $value]);
        return null;
    }

    public static function apply(array $params, int $offset, int $limit, ?array $after): array
    {
        if ($limit <= 0) {
            if (!empty($after)) {
                throw new InvalidArgumentException('search_after requires take()/size > 0');
            }
            return $params;
        }
        $params['size'] = $limit;
        if (empty($after)) {
            $params['from'] = $offset;
        } else {
            if (empty($params['body']['sort'])) {
                throw new InvalidArgumentException('search_after requires an explicit sort.');
            }
            $params['body']['search_after'] = $after;
            unset($params['from']);
        }
        return $params;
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
        if ($perPage > $maxWindow) {
            Log::warning('perPage exceeds max_result_window, clamped', [
                'index' => $index,
                'per_page' => $perPage,
                'max_result_window' => $maxWindow,
            ]);
            $perPage = $maxWindow;
            $page = 1;
        }

        // search_after 不发送 from，页码仅用于展示。
        if (!$hasCursor && $page * $perPage > $maxWindow) {
            $message = sprintf(
                'Requested page %d exceeds max_result_window (%d); use search_after for deep pagination.',
                $page,
                $maxWindow
            );
            if ($throw) {
                throw new RuntimeException($message, 500);
            }
            Log::warning($message, ['index' => $index, 'per_page' => $perPage]);
            $page = max(1, (int) floor($maxWindow / $perPage));
        }

        return [$page, $perPage];
    }

    public static function make(
        Collection $items,
        int $total,
        int $perPage,
        int $page,
        ?array $lastSort,
    ): LengthAwarePaginator {
        $query = request()->query();
        unset($query['page']);
        $paginator = new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => request()->url(),
            'query' => $query,
        ]);
        if ($lastSort) {
            $paginator->appends('last_sort', json_encode($lastSort));
            $paginator->last_sort = $lastSort;
        }
        return $paginator;
    }
}
