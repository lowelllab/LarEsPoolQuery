<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

/** @internal 额外读取一条，既判断是否还有下一页，也避免排序相同的记录跨页时被 ES 跳过。 */
final class SearchAfterPage
{
    private function __construct(
        public readonly Collection $items,
        public readonly ?array $lastSort,
        public readonly bool $hasMore,
    ) {
    }

    public static function requestSize(int $pageSize, int $maxWindow): int
    {
        if ($pageSize < 1 || $maxWindow < 2 || $pageSize > $maxWindow) {
            throw new InvalidArgumentException(
                'search_after pagination requires max_result_window >= 2 and a page size within the window. Consider PIT.'
            );
        }
        return $pageSize < $maxWindow ? $pageSize + 1 : $maxWindow;
    }

    /**
     * 扫描位置只由原始命中推进。对外只交付可见行和最后一条交付行的排序值。
     *
     * @param callable(?array,int):array $search
     * @param callable(array):Collection $process
     */
    public static function read(
        ?array $after,
        int $width,
        int $pageSize,
        int $maxWindow,
        callable $search,
        callable $process,
        int $maxRequests,
        bool $includeIndex = false,
    ): self {
        $rows = new Collection();
        $lastSort = null;
        $size = self::requestSize($pageSize, $maxWindow);
        for ($request = 0; $request < $maxRequests; ++$request) {
            $response = $search($after, $size);
            $hits = $response['hits']['hits'];
            $count = count($hits);
            if ($count > $size) {
                throw new UnexpectedValueException('search_after returned too many hits.');
            }
            $changes = [];
            foreach ($hits as $i => $hit) {
                $sort = $hit['sort'] ?? null;
                if (!self::validPosition($sort, $width, $after)) {
                    throw new UnexpectedValueException('Missing, malformed or repeated search_after sort values.');
                }
                $replacement = SearchAfterPaginator::snapshotSort($hit);
                if ($replacement !== null) {
                    $changes[$i] = $replacement;
                }
            }
            if ($changes) {
                $hits = array_replace($hits, $changes);
                $response['hits']['hits'] = $hits;
            }

            $full = $count === $size;
            $visible = $process($response);
            $positions = self::positions($hits, $visible, $includeIndex);
            foreach ($visible->values() as $n => $row) {
                $index = $positions[$n];
                if ($rows->count() === $pageSize) {
                    return new self($rows, $lastSort, true);
                }
                // 满批最后一条是探针。还需要续扫时会重新读取，不提前交付。
                if ($full && $index === $size - 1) {
                    break;
                }
                $lastSort = $hits[$index]['sort'];
                $rows->push($row);
                if ($rows->count() === $pageSize && $index + 1 < $count) {
                    self::checkBoundary($hits, $index);
                }
            }
            if (!$full) {
                return new self($rows, $lastSort, false);
            }
            self::checkBoundary($hits, $size - 2);
            $after = $hits[$size - 2]['sort'];
            // 未过滤的满窗口只需补读两条。连续过滤时适当扩大批次，避免逐条往返。
            $size = $visible->count() === $count
                ? self::requestSize(max(1, $pageSize - $rows->count()), $maxWindow)
                : min($maxWindow, max($size, min(256, $size * 2)));
        }
        throw new RuntimeException('Cursor scan exceeded cursor_max_requests. Move filters into the query or use pitIterator().');
    }

    /** 缓存只包含实际交付行。允许过滤后为空，存在下一页则本页一定已经填满。 */
    public static function validCached(
        array $items,
        array $page,
        int $perPage,
        int $width,
        ?array $after,
        bool $includeIndex,
    ): bool {
        [, $more, $last] = $page;
        if (!is_bool($more) || !array_is_list($items) || count($items) > $perPage
            || ($more && count($items) !== $perPage)) {
            return false;
        }
        foreach ($items as $row) {
            if (!is_array($row) || !(is_int($row['_id'] ?? null) || is_string($row['_id'] ?? null))
                || ($includeIndex && (!is_string($row['_index'] ?? null) || trim($row['_index']) === ''))
                || !self::validPosition($row['_sort'] ?? null, $width, $after)) {
                return false;
            }
            SearchAfterPaginator::cursor($row['_sort']);
        }
        return $last === ($items[array_key_last($items)]['_sort'] ?? null);
    }

    private static function validPosition(mixed $sort, int $width, ?array $after): bool
    {
        return is_array($sort) && array_is_list($sort) && count($sort) === $width
            && ($after === null || !SearchAfterPaginator::samePosition($sort, $after));
    }

    /** 只允许保序删行和字段整形，不能由处理器重排、复制或伪造下一页边界。 */
    private static function positions(array $hits, Collection $visible, bool $includeIndex): array
    {
        $index = 0;
        $positions = [];
        foreach ($visible as $row) {
            if ($includeIndex && (!is_array($row) || !is_string($row['_index'] ?? null) || trim($row['_index']) === '')) {
                throw new UnexpectedValueException('Cursor processResults must preserve _index.');
            }
            while (isset($hits[$index]) && (!is_array($row)
                || ($row['_id'] ?? null) !== $hits[$index]['_id']
                || ($includeIndex && $row['_index'] !== ($hits[$index]['_index'] ?? null))
                || ($row['_sort'] ?? null) !== $hits[$index]['sort'])) {
                ++$index;
            }
            if (!isset($hits[$index])) {
                throw new UnexpectedValueException('Cursor processResults must preserve hit order, _id and _sort.'
                    . ($includeIndex ? ' The original _index is required.' : ''));
            }
            $positions[] = $index++;
        }
        return $positions;
    }

    private static function checkBoundary(array $hits, int $index): void
    {
        if (SearchAfterPaginator::samePosition($hits[$index]['sort'], $hits[$index + 1]['sort'])) {
            throw new InvalidArgumentException(
                'Ambiguous search_after page boundary. Append a unique sortable field or use pitIterator().'
            );
        }
    }
}
