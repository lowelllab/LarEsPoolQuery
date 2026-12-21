<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Observability;

use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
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
        } elseif (ResponseGuard::isIncomplete($body) || !empty($body['errors']) || !empty($body['failures'])) {
            $outcome = 'partial';
            $reason = !empty($body['timed_out']) ? 'timeout' : 'partial_response';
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
        ];
    }
}
