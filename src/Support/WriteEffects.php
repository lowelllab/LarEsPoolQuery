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

    public static function document(string $action, array $response, ?int $status = null): array
    {
        $effects = new self();
        $status ??= is_int($response['status'] ?? null) ? $response['status'] : null;
        $effects->record($action, $response, $status);
        return $effects->summary();
    }

    public function record(string $action, array $item, ?int $status): void
    {
        $shards = is_array($item['_shards'] ?? null) ? ($item['_shards']['failed'] ?? null) : null;
        if (is_int($shards) && $shards > 0) {
            $this->counts['failed_shards'] += $shards;
        }
        // 超时或 5xx 可能发生在提交后。保留原始失败计数，效果只按明确的拒绝记录。
        if (($status !== null && $status >= 400 && $status < 500 && $status !== 408)
            || ($status === null && $action === 'delete' && ($item['result'] ?? null) === 'not_found')) {
            ++$this->counts['failed'];
            if ($status === 409) {
                ++$this->counts['conflicts'];
            }
            return;
        }

        $result = $item['result'] ?? null;
        if (($status !== null && ($status < 200 || $status >= 300))
            || isset($item['error']) || !empty($item['timed_out'])
            || !in_array($result, self::RESULTS[$action] ?? [], true)) {
            ++$this->counts['unknown'];
            return;
        }
        ++$this->counts[$result];
        if ($result === 'noop') {
            ++$this->noopByAction[$action];
        }
    }

    /** 只合并各批的固定计数，不再遍历响应项。 */
    public function merge(array $summary): void
    {
        foreach ($this->counts as $key => $count) {
            $this->counts[$key] = $count + $summary[$key];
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
