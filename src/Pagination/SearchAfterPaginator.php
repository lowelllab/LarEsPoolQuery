<?php

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use ReflectionReference;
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

    public static function cursor(mixed $value): array
    {
        // 保持对象与 JSON 列表的区别，防止 {"0": 1} 被当作有效游标。
        $cursor = is_string($value) ? json_decode($value, false, 512, JSON_BIGINT_AS_STRING) : $value;
        if (!is_array($cursor) || !$cursor || !array_is_list($cursor)) {
            throw new InvalidArgumentException('last_sort / search_after must be a non-empty list.');
        }
        $snapshot = [];
        foreach ($cursor as $entry) {
            if ((!is_scalar($entry) && $entry !== null) || (is_float($entry) && !is_finite($entry))
                || (is_string($entry) && preg_match('//u', $entry) !== 1)) {
                throw new InvalidArgumentException('Invalid last_sort / search_after value.');
            }
            // 外部客户端可能已将 unsigned_long 读成浮点数，转换成字符串也无法恢复末位。
            if (is_float($entry) && ($entry >= -(float) PHP_INT_MIN || $entry < (float) PHP_INT_MIN)) {
                throw new InvalidArgumentException('Unsafe floating-point cursor. Decode large integers as decimal strings.');
            }
            if (is_float($entry) && (float) json_encode($entry, JSON_THROW_ON_ERROR) !== $entry) {
                throw new InvalidArgumentException('Cursor would lose precision when encoded. Use serialize_precision=-1.');
            }
            // 拷贝标量值而不保留数组元素引用，确保后续续读和 rewind 使用原始边界。
            $snapshot[] = $entry;
        }
        return $snapshot;
    }

    /** 验证排序值。第三方客户端可能复用缓冲区，仅为带引用的命中生成替换项。 */
    public static function snapshotSort(array $hit): ?array
    {
        $snapshot = self::cursor($hit['sort']);
        if (ReflectionReference::fromArrayElement($hit, 'sort')) {
            return array_replace($hit, ['sort' => $snapshot]);
        }
        foreach ($snapshot as $key => $_) {
            if (ReflectionReference::fromArrayElement($hit['sort'], $key)) {
                return array_replace($hit, ['sort' => $snapshot]);
            }
        }
        return null;
    }

    /** JSON 的 1 和 1.0 是同一边界。区分数字字符串，不把精确的大整数转成浮点数。 */
    public static function samePosition(array $left, array $right, ?int $prefix = null): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $i => $value) {
            if ($i === $prefix) {
                break;
            }
            $other = $right[$i];
            if ($value === $other) {
                continue;
            }
            if (is_float($value)) {
                [$value, $other] = [$other, $value];
            }
            if (!is_int($value) || !is_float($other) || floor($other) !== $other || (int) $other !== $value) {
                return false;
            }
        }
        return true;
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
        self::assertCollapseSort($params['body']);
        if (count($after) !== self::sortWidth($sort)) {
            throw new InvalidArgumentException('search_after requires one value per sort field.');
        }
        $params['size'] = $limit;
        $params['body']['search_after'] = $after;
        unset($params['from']);
        return $params;
    }

    /** ES 只允许按同一个折叠字段做单字段续查。第一页就拒绝无法使用的下一页链接。 */
    public static function assertCollapseSort(array $body): void
    {
        $field = $body['collapse']['field'] ?? null;
        if ($field === null) {
            return;
        }
        $sort = $body['sort'] ?? [];
        $entry = $sort[0] ?? null;
        if (count($sort) !== 1 || ($entry !== $field && !(is_array($entry) && array_keys($entry) === [$field]))) {
            throw new InvalidArgumentException('With distinct(), search_after requires sorting only by the collapse field.');
        }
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

    /** @return array{int, ?int} 本页可读条数与窗口内的最大页码，游标模式不限制页码。 */
    public static function window(
        int $page,
        int $perPage,
        bool $hasCursor,
        int $maxWindow,
        bool $throw,
    ): array {
        if ($perPage < 1 || $maxWindow < 1 || $page < 1) {
            throw new InvalidArgumentException('page, perPage and max_result_window must be positive.');
        }

        $fullPages = intdiv($maxWindow, $perPage);
        if ($throw && ($perPage > $maxWindow || (!$hasCursor && $page > $fullPages))) {
            throw new RuntimeException(sprintf(
                'Requested page %d exceeds max_result_window (%d); use search_after for deep pagination.',
                $page,
                $maxWindow
            ), 500);
        }
        if ($hasCursor) {
            return [min($perPage, $maxWindow), null];
        }

        // 降级时允许读取窗口末尾不足整页的记录。先比较页码再计算偏移，防止大页码溢出。
        $last = $throw ? $fullPages : intdiv($maxWindow - 1, $perPage) + 1;
        $size = $page > $last ? 0 : min($perPage, $maxWindow - ($page - 1) * $perPage);
        return [$size, $last];
    }

    public static function make(
        Collection $items,
        int $total,
        int $perPage,
        int $page,
        ?array $lastSort,
        ?bool $canAdvance = null,
        ?PaginationContext $context = null,
        ?int $maxPage = null,
        ?bool $hasNextGroup = null,
    ): LengthAwarePaginator {
        $context ??= PaginationContext::resolve(null);
        $paginator = new ResultPaginator($items, $total, $perPage, $page, $context->options(), $maxPage);
        $paginator->last_sort = $lastSort;
        if ($hasNextGroup !== null) {
            $paginator->observeNextGroup($hasNextGroup);
        }
        if ($canAdvance !== null) {
            $paginator->forwardOnly($canAdvance ? [
                'last_sort' => json_encode($lastSort, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            ] : [], $canAdvance);
        }
        return $paginator;
    }
}
