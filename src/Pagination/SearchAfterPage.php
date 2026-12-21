<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use UnexpectedValueException;

/** @internal 额外读取一条，既判断是否还有下一页，也避免排序相同的记录跨页时被 ES 跳过。 */
final class SearchAfterPage
{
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
     * 每次 search 返回已经整形的行。返回集合最多包含 pageSize + 1 条，由调用方去掉预读行。
     *
     * @param callable(?array,int):Collection $search
     */
    public static function read(
        ?array $after,
        int $width,
        int $pageSize,
        int $maxWindow,
        callable $search,
    ): Collection {
        /** @var Collection<int, array{_sort: list<mixed>, ...}> $rows */
        $rows = new Collection();
        do {
            $remaining = $pageSize - $rows->count();
            $size = self::requestSize($remaining, $maxWindow);
            $batch = $search($after, $size);
            if ($batch->count() > $size) {
                throw new UnexpectedValueException('search_after returned too many hits.');
            }
            $previous = null;
            $read = 0;
            foreach ($batch as $row) {
                $sort = $row['_sort'] ?? null;
                if (!is_array($sort) || !array_is_list($sort) || count($sort) !== $width || $sort === $after) {
                    throw new UnexpectedValueException('Missing, malformed or repeated search_after sort values.');
                }
                SearchAfterPaginator::cursor($sort);
                if (++$read === $size && $sort === $previous) {
                    throw new InvalidArgumentException(
                        'Ambiguous search_after page boundary. Append a unique sortable field or use pitIterator().'
                    );
                }
                $rows->push($row);
                $previous = $sort;
            }
            if ($batch->count() < $size || $size > $remaining) {
                break;
            }
            // 页大小恰等于窗口时，最后一行兼作预读。从倒数第二行起再请求两条。
            $rows->pop();
            $after = $rows->last()['_sort'];
        } while (true);
        return $rows;
    }
}
