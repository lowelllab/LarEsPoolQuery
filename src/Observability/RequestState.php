<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Observability;

use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
use Lowell\EsQueryBuilder\Support\BulkItem;
use Throwable;

/** @internal 仅保存一次同步 SDK 调用的计数和时钟，响应与异常不留存在常驻进程中。 */
final class RequestState
{
    public int $attempts = 0;
    public int $probes = 0;
    public int $failedProbes = 0;
    public bool $requestLimitedByBudget = false;
    public bool $connectLimitedByBudget = false;
    public ?int $status = null;
    public ?string $lastFailure = null;
    public ?string $retryReason = null;
    public bool $exhausted = false;

    public function __construct(public readonly float $started)
    {
    }

    public function event(string $operation, float $duration, array|bool|null $response, ?Throwable $error): array
    {
        // 元数据响应以索引名称为键。名为 error 或 timed_out 的合法索引不代表请求失败。
        $keyedByIndex = in_array($operation, ['getIndex', 'getSettings', 'getMapping', 'getAlias'], true);
        $body = is_array($response) && !$keyedByIndex ? $response : [];
        $bulk = $operation === 'bulk' && array_key_exists('items', $body) ? self::bulkMetrics($body) : [];
        $status = $this->status;
        if ($status === null && $error !== null && $error->getCode() >= 400 && $error->getCode() <= 599) {
            $status = (int) $error->getCode();
        }
        $outcome = 'success';
        $reason = null;
        if ($error !== null) {
            $outcome = 'failure';
            $reason = $this->exhausted ? 'timeout' : ($this->lastFailure ?? FailureClassifier::classify($error));
        } elseif (isset($body['error']) || ($body['acknowledged'] ?? true) === false || ($body['succeeded'] ?? true) === false) {
            $outcome = 'failure';
            $reason = $this->lastFailure ?? 'server';
        } elseif (!empty($bulk['bulk_failed']) && $bulk['bulk_succeeded'] === 0) {
            $outcome = 'failure';
            $types = $bulk['bulk_failure_types'];
            $reason = count($types) === 1 ? array_key_first($types) : 'partial_response';
        } elseif (ResponseGuard::isIncomplete($body) || !empty($bulk['bulk_failed'])
            || !empty($body['errors']) || !empty($body['failures'])) {
            $outcome = 'partial';
            $reason = !empty($body['timed_out']) ? 'timeout' : 'partial_response';
        } elseif ($bulk === null) {
            $outcome = 'failure';
            $reason = 'invalid_response';
        }

        return [
            'type' => 'request',
            'operation' => $operation,
            'outcome' => $outcome,
            'error_type' => $reason,
            'status' => $status,
            'duration_ms' => round($duration * 1000, 3),
            'took_ms' => is_int($body['took'] ?? null) ? $body['took'] : null,
            'failed_shards' => is_int($body['_shards']['failed'] ?? null) ? $body['_shards']['failed'] : null,
            'attempts' => $this->attempts,
            'retries' => max(0, $this->attempts - 1),
            'retry_reason' => $this->retryReason,
            'probes' => $this->probes,
            'failed_probes' => $this->failedProbes,
            'budget_exhausted' => $this->exhausted,
        ] + ($bulk ?? []);
    }

    /** 只聚合当前响应中的固定分类与数量。无法判定时不推测写入结果。 */
    private static function bulkMetrics(array $body): ?array
    {
        $items = $body['items'];
        if (!is_array($items) || !array_is_list($items) || $items === []) {
            return null;
        }
        $failed = 0;
        $types = [];
        foreach ($items as $item) {
            $detail = BulkItem::detail($item);
            if ($detail === null) {
                return null;
            }
            if (BulkItem::failed($detail)) {
                ++$failed;
                $status = $detail['status'];
                $type = $status >= 400 && $status <= 599 ? FailureClassifier::http($status) : 'invalid_response';
                $types[$type] = ($types[$type] ?? 0) + 1;
            }
        }
        if (!empty($body['errors']) && $failed === 0) {
            return null;
        }
        return [
            'bulk_succeeded' => count($items) - $failed,
            'bulk_failed' => $failed,
            'bulk_failure_types' => $types,
        ];
    }
}
