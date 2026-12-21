<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Client;

use Closure;
use GuzzleHttp\Ring\Core;
use GuzzleHttp\Ring\Future\FutureArrayInterface;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Throwable;

/** @internal 7.17 使用 RingPHP。必须在 SDK 重试回调之前观察原始 cURL 响应。 */
final class MonitoredRingHandler
{
    private readonly Closure $send;

    public function __construct(callable $send, private readonly RequestMonitor $monitor)
    {
        $this->send = Closure::fromCallable($send);
    }

    public function __invoke(array $request): FutureArrayInterface
    {
        $probe = self::isProbe($request);
        if ($probe) {
            $timeout = $this->monitor->probeTimeout();
            $limits = ['timeout' => $timeout, 'connect_timeout' => $timeout];
        } else {
            $limits = $this->monitor->beginAttempt($request['client'] ?? []);
        }
        foreach ($limits as $key => $limit) {
            $request['client'][$key] = $limit;
        }
        // RingPHP 中自定义 cURL 选项优先，不能让它们覆盖剩余预算。
        unset(
            $request['client']['curl'][CURLOPT_TIMEOUT],
            $request['client']['curl'][CURLOPT_TIMEOUT_MS],
            $request['client']['curl'][CURLOPT_CONNECTTIMEOUT],
            $request['client']['curl'][CURLOPT_CONNECTTIMEOUT_MS],
        );
        $request['client']['curl'][CURLOPT_NOSIGNAL] = true;
        $failed = function (Throwable $failure) use ($probe): never {
            if ($probe) {
                $this->monitor->endProbe(false);
            } else {
                $this->monitor->endAttempt(null, $failure);
            }
            throw $failure;
        };
        try {
            $future = ($this->send)($request);
        } catch (Throwable $failure) {
            $failed($failure);
        }

        return Core::proxy(
            $future,
            function (array $response) use ($probe): array {
                $status = $response['status'] ?? null;
                $error = $response['error'] ?? null;
                $errno = $response['curl']['errno'] ?? null;
                if ($probe) {
                    $this->monitor->endProbe(!$error && !$errno && $status >= 200 && $status < 300);
                } else {
                    $this->monitor->endAttempt($status, $error, $errno, !empty($response['transfer_stats']['request_size']));
                }
                return $response;
            },
            $failed,
        );
    }

    private static function isProbe(array $request): bool
    {
        // 7.17 的 ping 和 sniff 都自带 timeout 与 never_retry，URI 可能带代理路径前缀。
        $client = $request['client'] ?? [];
        if (empty($client['never_retry']) || !isset($client['timeout'])) {
            return false;
        }
        return match ($request['http_method']) {
            'HEAD' => !empty($client['verbose']) && str_ends_with($request['uri'], '/'),
            'GET' => str_ends_with($request['uri'], '/_nodes/'),
            default => false,
        };
    }
}
