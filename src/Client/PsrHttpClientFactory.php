<?php

namespace Lowell\EsQueryBuilder\Client;

use GuzzleHttp\Client;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Psr\Http\Client\ClientInterface;

/**
 * 为主请求、探活与软嗅探构造 PSR-18 客户端。
 *
 * ES 9 的内置 HTTP 客户端不一定能被 PSR-18 自动发现。
 * 显式使用 Guzzle，让嗅探与故障节点恢复都能设置超时和 TLS 验证策略。
 */
final class PsrHttpClientFactory
{
    private const DEFAULT_TIMEOUT_SECONDS = 2.0;

    public static function forRequests(bool $sslVerification, RequestMonitor $monitor): ClientInterface
    {
        return new MonitoredHttpClient(new Client(['verify' => $sslVerification]), $monitor);
    }

    public static function make(
        bool $sslVerification,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?RequestMonitor $monitor = null,
    ): ClientInterface {
        // Guzzle 中 0 表示无限等待，不能阻塞节点选择。
        $timeout = is_finite($timeoutSeconds) && $timeoutSeconds >= 0.001 ? $timeoutSeconds : self::DEFAULT_TIMEOUT_SECONDS;

        $client = new Client([
            'verify' => $sslVerification,
            'http_errors' => false,
            'timeout' => $timeout,
            'connect_timeout' => $timeout,
        ]);
        return $monitor === null ? $client : new MonitoredHttpClient($client, $monitor, probe: true);
    }
}
