<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Support;

/** @internal 批量写入和请求观测共享逐项判定，出错时不读取原始错误文本。 */
final class BulkItem
{
    public static function detail(mixed $item, ?string $expectedAction = null): ?array
    {
        if (!is_array($item) || count($item) !== 1) {
            return null;
        }
        if ($expectedAction === null) {
            $expectedAction = array_key_first($item);
            if (!in_array($expectedAction, ['index', 'create', 'update', 'delete'], true)) {
                return null;
            }
        }
        $detail = $item[$expectedAction] ?? null;
        return is_array($detail) && is_int($detail['status'] ?? null) ? $detail : null;
    }

    public static function failed(array $detail): bool
    {
        // 删除不存在的文档会返回 404，但可能没有 error，顶层 errors 也可能为 false。
        return isset($detail['error']) || $detail['status'] < 200 || $detail['status'] >= 300;
    }
}
