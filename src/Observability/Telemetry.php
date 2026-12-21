<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Observability;

use Closure;
use Fiber;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use WeakMap;

/** 一个客户端对应一个观测出口。事件只携带固定的分类和数值，不传请求、响应或异常对象。 */
final class Telemetry
{
    /** @var WeakMap<EsClientInterface, self>|null */
    private static ?WeakMap $clients = null;
    private static ?self $disabled = null;
    private ?Closure $observer = null;
    private ?LoggerInterface $logger = null;
    private bool $log = false;
    private float $slowMs;
    private ?WeakMap $dispatching = null;

    public function __construct(array $options = [])
    {
        $observer = $options['observer'] ?? null;
        $logger = $options['logger'] ?? null;
        $slow = $options['slow_ms'] ?? 1000;
        $enabled = filter_var($options['enabled'] ?? ($observer !== null || $logger !== null),
            FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null || ($observer !== null && !is_callable($observer))
            || ($logger !== null && !$logger instanceof LoggerInterface)
            || !is_numeric($slow) || !is_finite((float) $slow) || $slow < 0) {
            throw new InvalidArgumentException('Invalid observability.enabled, observer, logger or slow_ms.');
        }
        $this->slowMs = (float) $slow;
        if ($enabled) {
            $this->observer = $observer === null ? null : Closure::fromCallable($observer);
            $this->logger = $logger;
            $this->log = $logger !== null || $observer === null;
        }
    }

    public static function register(EsClientInterface $client, array|self $options): void
    {
        self::$clients ??= new WeakMap();
        self::$clients[$client] = is_array($options) ? new self($options) : $options;
    }

    public static function forClient(EsClientInterface $client): self
    {
        return self::$clients[$client] ?? (self::$disabled ??= new self());
    }

    public function enabled(): bool
    {
        return $this->log || $this->observer !== null;
    }

    /** @internal 查询层的缓存和降级事件与请求级事件独立计数。 */
    public function signal(string $operation, string $outcome, array $metrics = []): void
    {
        if (!$this->enabled()) {
            return;
        }
        $type = str_starts_with($operation, 'cache.') ? 'cache' : 'query';
        $event = compact('type', 'operation', 'outcome');
        foreach (['wait_ms', 'wait_attempts', 'error_type', 'reason'] as $name) {
            if (isset($metrics[$name]) && is_scalar($metrics[$name])) {
                $event[$name] = $metrics[$name];
            }
        }
        $this->dispatch($event, in_array($outcome, ['error', 'fallback', 'clamped'], true) ? 'warning' : 'debug');
    }

    /** @internal 由 RequestMonitor 构造事件，失败和慢请求各只发送一次。 */
    public function request(array $event): void
    {
        $event['slow'] = $event['duration_ms'] >= $this->slowMs;
        $level = $event['outcome'] !== 'success' || $event['slow'] ? 'warning' : 'info';
        $this->dispatch($event, $level);
    }

    private function dispatch(array $event, string $level): void
    {
        $key = Fiber::getCurrent() ?? $this;
        $this->dispatching ??= new WeakMap();
        if (isset($this->dispatching[$key])) {
            return;
        }
        $this->dispatching[$key] = true;
        try {
            if ($this->observer !== null) {
                try {
                    ($this->observer)($event);
                } catch (Throwable) {
                    // 观测后端不可用时，仍可独立记录日志。
                }
            }
            if ($this->log) {
                try {
                    ($this->logger ?? Log::getFacadeRoot())?->log($level, 'Elasticsearch ' . $event['type'], $event);
                } catch (Throwable) {
                    // 监控不能掩盖原异常，也不能让成功写入被调用方误判为失败。
                }
            }
        } finally {
            unset($this->dispatching[$key]);
        }
    }
}
