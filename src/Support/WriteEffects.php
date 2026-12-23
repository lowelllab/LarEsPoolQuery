<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Support;

/** @internal 只累计 ES 明确报告的写入效果，不推断最终文档状态或是否可以重放。 */
final class WriteEffects
{
    private const RESULTS = [
        'index' => ['created', 'updated', 'noop'],
        'create' => ['created', 'noop'],
        // upsert 走 update，原生脚本还可在 update 时删除文档。
        'update' => ['created', 'updated', 'deleted', 'noop'],
        'delete' => ['deleted'],
    ];

    private array $counts = [
        'created' => 0, 'updated' => 0, 'deleted' => 0, 'noop' => 0,
        'conflicts' => 0, 'failed' => 0, 'failed_shards' => 0, 'unknown' => 0,
    ];
    private array $noopByAction = ['index' => 0, 'create' => 0, 'update' => 0];
    private bool $hasShardCount = false;
    private bool $partialShards = false;

    /** 只认明确的拒绝。超时和 5xx 可能发生在提交之后。 */
    public static function rejected(int $status): bool
    {
        return $status >= 400 && $status < 500 && $status !== 408;
    }

    /** 单条与 Bulk 共用。主分片已生效和副本异常可同时成立，分片信息另行统计。 */
    public static function outcome(string $action, array $item, ?int $status = null): string
    {
        $status ??= is_int($item['status'] ?? null) ? $item['status'] : null;
        $result = $item['result'] ?? null;
        if (($status !== null && self::rejected($status))
            || ($status === null && $action === 'delete' && $result === 'not_found')) {
            return 'failed';
        }
        if (($status !== null && ($status < 200 || $status >= 300))
            || isset($item['error']) || !empty($item['timed_out'])
            || !in_array($result, self::RESULTS[$action] ?? [], true)) {
            return 'unknown';
        }
        return $result;
    }

    public static function document(string $action, array $response, ?int $status = null): array
    {
        $effects = new self();
        $status ??= is_int($response['status'] ?? null) ? $response['status'] : null;
        $effects->record($action, $response, $status);
        return $effects->summary();
    }

    public function record(string $action, array $item, ?int $status): string
    {
        $shards = $item['_shards'] ?? null;
        if (is_array($shards)) {
            $failed = $shards['failed'] ?? null;
            if (is_int($failed) && $failed >= 0) {
                $this->hasShardCount = true;
                $this->counts['failed_shards'] += $failed;
            }
            if (($failed ?? 0) !== 0 || !empty($shards['failures'])) {
                $this->partialShards = true;
            }
        }
        $result = self::outcome($action, $item, $status);
        ++$this->counts[$result];
        if ($status === 409) {
            ++$this->counts['conflicts'];
        } elseif ($result === 'noop') {
            ++$this->noopByAction[$action];
        }
        return $result;
    }

    /** 单次请求事件区分 ES 明确报告了零次失败和完全没有提供分片计数。 */
    public function reportedShardFailures(): ?int
    {
        return $this->hasShardCount ? $this->counts['failed_shards'] : null;
    }

    public function hasPartialShards(): bool
    {
        return $this->partialShards;
    }

    /** 只合并各批的固定计数，不再遍历响应项。 */
    public function merge(array $summary): void
    {
        foreach ($this->counts as $key => $count) {
            $this->counts[$key] = $count + $summary[$key];
        }
        // 聚合摘要中的 0 也可能来自未提供分片计数的响应，只有正数能证明部分失败。
        if ($summary['failed_shards'] > 0) {
            $this->hasShardCount = $this->partialShards = true;
        }
        foreach ($this->noopByAction as $action => $count) {
            $this->noopByAction[$action] = $count + $summary['noop_by_action'][$action];
        }
    }

    public function summary(): array
    {
        return $this->counts + [
            'applied' => $this->counts['created'] + $this->counts['updated'] + $this->counts['deleted'],
            'noop_by_action' => $this->noopByAction,
        ];
    }
}
