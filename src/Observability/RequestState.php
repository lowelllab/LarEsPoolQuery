<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Observability;

use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
use Lowell\EsQueryBuilder\Support\BulkItem;
use Lowell\EsQueryBuilder\Support\WriteEffects;
use Lowell\EsQueryBuilder\Support\WriteResponse;
use Throwable;
use UnexpectedValueException;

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

    public function event(
        string $operation,
        float $duration,
        array|bool|null $response,
        ?Throwable $error,
        ?array $bulkBody = null,
    ): array {
        // 元数据响应以索引名称为键。名为 error 或 timed_out 的合法索引不代表请求失败。
        $keyedByIndex = in_array($operation, ['getIndex', 'getSettings', 'getMapping', 'getAlias'], true);
        $body = is_array($response) && !$keyedByIndex ? $response : [];
        $failedShards = is_int($body['_shards']['failed'] ?? null) ? $body['_shards']['failed'] : null;
        $partialShards = false;
        $bulk = [];
        if ($operation === 'bulk' && $error === null) {
            $effects = new WriteEffects();
            $bulk = self::bulkMetrics($body, $bulkBody, $effects);
            // 必须先核对完整批次，不能把不完整响应中前几项的数字当成整批指标。
            if ($bulk !== null) {
                $failedShards = $effects->reportedShardFailures() ?? $failedShards;
                $partialShards = $effects->hasPartialShards();
            }
        }
        $confirmed = match ($operation) {
            'createIndex', 'deleteIndex', 'putMapping', 'putSettings' =>
                WriteResponse::acknowledged($body) && WriteResponse::shardsReady($body),
            'updateAliases' => WriteResponse::aliases($body),
            'refreshIndex' => WriteResponse::refreshed($body),
            'index', 'create', 'update', 'delete' => WriteResponse::document($operation, $body),
            'updateByQuery' => WriteResponse::byQuery($body, 'updated'),
            'deleteByQuery' => WriteResponse::byQuery($body, 'deleted'),
            'bulk' => $bulk !== null,
            default => null,
        };
        $status = $this->status;
        if ($status === null && $error !== null && $error->getCode() >= 400 && $error->getCode() <= 599) {
            $status = (int) $error->getCode();
        }
        // 外部 SDK 可能不提供 HTTP 状态，此时只判断适配器是否收到了响应。
        $transportOk = $status === null ? $error === null && $response !== null
            : $status >= 200 && $status < 300 && $this->lastFailure === null;
        $metrics = $bulk ?? [];
        if ($operation === 'bulk') {
            $metrics['write_effects'] = $transportOk && !isset($body['error']) ? ($bulk['write_effects'] ?? null) : null;
        } elseif (in_array($operation, ['index', 'create', 'update', 'delete'], true)) {
            $metrics['write_effects'] = WriteEffects::document($operation, $body, $status);
        }
        // 状态成功只用于原有的逐项计数。缺少可信效果时不能发出写入已确认事件。
        $unknown = !empty($metrics['write_effects']['unknown']);
        $mixed = $unknown && (!empty($bulk['write_effects']['applied']) || !empty($bulk['write_effects']['noop']));
        $outcome = 'success';
        $reason = null;
        if ($error !== null) {
            $outcome = 'failure';
            $reason = $this->exhausted ? 'timeout' : ($this->lastFailure ?? FailureClassifier::classify($error));
        } elseif (($confirmed !== null && !$transportOk) || isset($body['error'])
            || ($body['acknowledged'] ?? true) === false || ($body['succeeded'] ?? true) === false) {
            $outcome = 'failure';
            $reason = $this->lastFailure ?? 'server';
        } elseif (!empty($bulk['bulk_failed']) && $bulk['bulk_succeeded'] === 0) {
            $outcome = 'failure';
            $types = $bulk['bulk_failure_types'];
            $reason = count($types) === 1 ? array_key_first($types) : 'partial_response';
        } elseif (ResponseGuard::isIncomplete($body) || $partialShards || $mixed || !empty($bulk['bulk_failed'])
            || !empty($body['errors']) || !empty($body['failures']) || ($body['shards_acknowledged'] ?? true) === false) {
            $outcome = 'partial';
            $reason = !empty($body['timed_out']) ? 'timeout' : 'partial_response';
        } elseif ($confirmed === false || $unknown || !empty($metrics['write_effects']['failed'])) {
            $outcome = 'failure';
            $reason = 'invalid_response';
        }

        return [
            'type' => 'request',
            'operation' => $operation,
            'outcome' => $outcome,
            'transport_outcome' => $transportOk ? 'success' : 'failure',
            'write_confirmed' => $confirmed === null ? null : $outcome === 'success',
            'error_type' => $reason,
            'status' => $status,
            'duration_ms' => round($duration * 1000, 3),
            'took_ms' => is_int($body['took'] ?? null) ? $body['took'] : null,
            'failed_shards' => $failedShards,
            'attempts' => $this->attempts,
            'retries' => max(0, $this->attempts - 1),
            'retry_reason' => $this->retryReason,
            'probes' => $this->probes,
            'failed_probes' => $this->failedProbes,
            'budget_exhausted' => $this->exhausted,
        ] + $metrics;
    }

    /** 只聚合当前响应中的固定分类与数量。无法判定时不推测写入结果。 */
    private static function bulkMetrics(array $body, ?array $requestBody, WriteEffects $effects): ?array
    {
        $types = [];
        try {
            $failed = BulkItem::inspect(
                $body, $requestBody,
                onFailure: static function (int $status, int $offset, bool $timedOut) use (&$types): void {
                    $type = match (true) {
                        $timedOut && !WriteEffects::rejected($status) => 'timeout',
                        $status >= 400 && $status <= 599 => FailureClassifier::http($status),
                        default => 'invalid_response',
                    };
                    $types[$type] = ($types[$type] ?? 0) + 1;
                },
                effects: $effects,
            );
        } catch (UnexpectedValueException) {
            return null;
        }
        return [
            'bulk_succeeded' => count($body['items']) - $failed,
            'bulk_failed' => $failed,
            'bulk_failure_types' => $types,
            'write_effects' => $effects->summary(),
        ];
    }
}
