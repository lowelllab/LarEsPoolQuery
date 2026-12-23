<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Support;

use Closure;
use UnexpectedValueException;

/** @internal 批量写入和请求观测共享逐项判定，出错时不读取原始错误文本。 */
final class BulkItem
{
    /**
     * 逐项核对动作和结果，只访问请求中的动作行，避免额外复制操作列表或遍历文档内容。
     * @param null|Closure(string): void $onSuccess 通知管理器失效实际写入的索引。
     * @param null|Closure(int, int, bool): void $onFailure 状态码、本批从零开始的操作下标和超时标志。
     * @param null|Closure(?string): void $onCreation 新文档或可能已建索引的失败项。
     * @param null|Closure(?string): void $onUnknown 写入效果未知，缺失目标时传 null。
     * @return int 失败项数
     */
    public static function inspect(
        array $response,
        ?array $requestBody,
        ?Closure $onSuccess = null,
        ?Closure $onFailure = null,
        ?Closure $onCreation = null,
        ?WriteEffects $effects = null,
        ?Closure $onUnknown = null,
    ): int {
        $items = $response['items'] ?? null;
        if (!is_bool($response['errors'] ?? null) || !is_int($response['took'] ?? null)
            || !is_array($items) || !array_is_list($items) || $items === []) {
            throw new UnexpectedValueException('Incomplete Elasticsearch bulk response.');
        }
        $line = $failed = 0;
        foreach ($items as $i => $item) {
            $detail = self::detail($item);
            if ($detail === null) {
                throw new UnexpectedValueException("Invalid Elasticsearch bulk response at offset {$i}.");
            }
            $action = array_key_first($item);
            if ($requestBody !== null) {
                $metadata = $requestBody[$line] ?? null;
                if (!is_array($metadata) || count($metadata) !== 1 || array_key_first($metadata) !== $action) {
                    throw new UnexpectedValueException("Mismatched Elasticsearch bulk action at offset {$i}.");
                }
                $line += $action === 'delete' ? 1 : 2;
            }
            $outcome = $effects?->record($action, $detail, $detail['status'])
                ?? WriteEffects::outcome($action, $detail, $detail['status']);
            if (self::failed($detail)) {
                ++$failed;
                $onFailure?->__invoke($detail['status'], $i, !empty($detail['timed_out']));
                $name = $detail['_index'] ?? null;
                $target = is_string($name) && $name !== '' ? $name : null;
                // 删除也可能已提交，且缓存失效不能取决于是否启用效果统计或自动建索引。
                if ($onUnknown && $outcome === 'unknown') {
                    $onUnknown($target);
                } elseif ($onCreation && $detail['status'] !== 409 && $action !== 'delete') {
                    // ES 可能先建索引，再因 Mapping 拒绝文档。删除和版本冲突无需检查。
                    $onCreation($target);
                }
                continue;
            }
            if (!is_string($detail['_index'] ?? null) || $detail['_index'] === '' || !isset($detail['_id'])) {
                throw new UnexpectedValueException("Missing bulk document metadata at offset {$i}.");
            }
            $onSuccess?->__invoke($detail['_index']);
            if ($onUnknown && $outcome === 'unknown') {
                // 2xx 仍计入 succeeded，但不能根据缺失或矛盾的 result 排除别名变更。
                $onUnknown($detail['_index']);
            } elseif ($onCreation && ($detail['status'] === 201 || ($detail['result'] ?? null) === 'created')) {
                $onCreation($detail['_index']);
            }
        }
        if ($requestBody !== null && $line !== count($requestBody)) {
            throw new UnexpectedValueException('Incomplete Elasticsearch bulk response.');
        }
        if ($response['errors'] && !$failed) {
            throw new UnexpectedValueException('Elasticsearch reported bulk errors without a failed item.');
        }
        return $failed;
    }

    /** @return array{status:int, _index?:mixed, result?:mixed, error?:mixed, ...}|null */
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

    /** @param array{status:int, error?:mixed, ...} $detail */
    public static function failed(array $detail): bool
    {
        // 删除不存在的文档会返回 404，但可能没有 error，顶层 errors 也可能为 false。
        return isset($detail['error']) || !empty($detail['timed_out'])
            || $detail['status'] < 200 || $detail['status'] >= 300;
    }
}
