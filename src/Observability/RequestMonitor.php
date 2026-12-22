<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Observability;

use Closure;
use Fiber;
use InvalidArgumentException;
use Throwable;
use WeakMap;

/** @internal SDK 调用提供总预算，HTTP 层在每次实际发包前重新计算余额。时间单位为秒。 */
final class RequestMonitor
{
    private readonly float $connect;
    private readonly float $request;
    private readonly float $total;
    private readonly float $probe;
    public readonly Telemetry $telemetry;
    /** @var WeakMap<object, RequestState> */
    private WeakMap $states;

    public function __construct(array $config = [], private readonly ?Closure $clock = null)
    {
        $this->connect = self::seconds($config, 'connect_timeout', 2);
        $this->request = self::seconds($config, 'request_timeout', 30);
        $this->total = self::seconds($config, 'total_timeout', 60);
        $this->probe = self::seconds($config, 'probe_timeout', 2);
        if (!is_array($config['observability'] ?? [])) {
            throw new InvalidArgumentException('client.observability must be an array.');
        }
        $this->telemetry = new Telemetry($config['observability'] ?? []);
        $this->states = new WeakMap();
    }

    private static function seconds(array $config, string $name, float $default): float
    {
        $value = $config[$name] ?? $default;
        // cURL 毫秒选项截断为 0 就会变为无限等待。
        if (!is_numeric($value) || !is_finite((float) $value) || $value < 0.001 || $value > 2147483) {
            throw new InvalidArgumentException("{$name} must be a positive timeout between 0.001 and 2147483 seconds.");
        }
        return (float) $value;
    }

    private function now(): float
    {
        return $this->clock === null ? hrtime(true) / 1e9 : ($this->clock)();
    }

    public function run(
        string $operation,
        callable $send,
        ?Telemetry $telemetry = null,
        mixed $queryBody = null,
    ): array|bool {
        $telemetry ??= $this->telemetry;
        $key = Fiber::getCurrent() ?? $this;
        $parent = $this->states[$key] ?? null;
        $this->states[$key] = $state = new RequestState($this->now());
        $result = $error = null;
        try {
            return $result = $send();
        } catch (Throwable $failure) {
            $error = $failure;
            throw $failure;
        } finally {
            if ($parent === null) {
                unset($this->states[$key]);
            } else {
                $this->states[$key] = $parent;
            }
            if ($telemetry->enabled()) {
                try {
                    // Bulk 请求仅用于对照动作行。不能作为 DSL 进行分析或传给观测出口。
                    $bulkBody = null;
                    if ($operation === 'bulk') {
                        if (is_array($queryBody) && array_is_list($queryBody)
                            && ($queryBody === [] || is_array($queryBody[0]))) {
                            $bulkBody = $queryBody;
                        }
                        $queryBody = null;
                    }
                    $event = $state->event($operation, $this->now() - $state->started, $result, $error, $bulkBody);
                    $telemetry->request($event, $queryBody);
                } catch (Throwable) {
                    // 监控不可改变调用结果，尤其是已经提交的写入。
                }
            }
        }
    }

    private function remaining(?RequestState $state): float
    {
        if ($state === null) {
            return $this->total;
        }
        $remaining = $this->total - ($this->now() - $state->started);
        if ($state->exhausted || $remaining < 0.001) {
            $state->exhausted = true;
            throw new RequestTimeoutException('Elasticsearch request exceeded its total time budget.');
        }
        return $remaining;
    }

    /** @return array{connect_timeout:float,timeout:float} */
    public function beginAttempt(array $overrides = []): array
    {
        $state = $this->states[Fiber::getCurrent() ?? $this] ?? null;
        $remaining = $this->remaining($state);
        // RingPHP 允许在单次请求上指定更短的时限。
        $request = (float) ($overrides['timeout'] ?? 0);
        $connect = (float) ($overrides['connect_timeout'] ?? 0);
        $timeout = min($remaining, $this->request, $request >= 0.001 ? $request : INF);
        $connectTimeout = min($this->connect, $timeout, $connect >= 0.001 ? $connect : INF);
        if ($state !== null) {
            $state->requestLimitedByBudget = $timeout === $remaining;
            $state->connectLimitedByBudget = $connectTimeout === $remaining;
            ++$state->attempts;
            $state->retryReason = $state->lastFailure;
            $state->status = $state->lastFailure = null;
        }
        return ['connect_timeout' => $connectTimeout, 'timeout' => $timeout];
    }

    public function endAttempt(?int $status, ?Throwable $failure = null, ?int $errno = null, bool $sent = false): void
    {
        $state = $this->states[Fiber::getCurrent() ?? $this] ?? null;
        if ($state === null) {
            return;
        }
        $state->status = $status > 0 ? $status : null;
        if ($failure !== null || $errno) {
            $state->lastFailure = $failure !== null
                ? FailureClassifier::classify($failure, $errno)
                : ($errno === 28 ? 'timeout' : 'connection');
            // cURL 的 28 同时表示连接和请求超时。已发送请求时按请求时限判断，
            // 否则按连接时限判断。总预算触发的超时不得因计时器提前返回而重发。
            $limited = $sent ? $state->requestLimitedByBudget : $state->connectLimitedByBudget;
            $remaining = $this->total - ($this->now() - $state->started);
            if ($state->lastFailure === 'timeout' && ($limited || $remaining < 0.001)) {
                $state->exhausted = true;
            }
        } elseif ($status >= 400) {
            $state->lastFailure = FailureClassifier::http($status);
        }
    }

    public function probeTimeout(): float
    {
        $state = $this->states[Fiber::getCurrent() ?? $this] ?? null;
        return min($this->probe, $this->remaining($state));
    }

    public function endProbe(bool $successful): void
    {
        $state = $this->states[Fiber::getCurrent() ?? $this] ?? null;
        if ($state !== null) {
            ++$state->probes;
            if (!$successful) {
                ++$state->failedProbes;
            }
        }
    }
}
