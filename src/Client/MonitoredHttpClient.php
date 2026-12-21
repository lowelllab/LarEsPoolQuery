<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/** @internal 每次 SDK 重试重新计算时限，连接池探测与业务请求分别计数。 */
final class MonitoredHttpClient implements ClientInterface
{
    public function __construct(
        private readonly Client $client,
        private readonly RequestMonitor $monitor,
        private readonly bool $probe = false,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        // 保留 Guzzle sendRequest 的 PSR-18 行为，4xx / 5xx 由 SDK 解释，禁止跟随重定向。
        $options = ['allow_redirects' => false, 'http_errors' => false];
        if ($this->probe) {
            $timeout = $this->monitor->probeTimeout();
            $status = null;
            try {
                $response = $this->client->send($request, $options + ['connect_timeout' => $timeout, 'timeout' => $timeout]);
                $status = $response->getStatusCode();
                return $response;
            } finally {
                $this->monitor->endProbe($status >= 200 && $status < 300);
            }
        }

        $timeouts = $this->monitor->beginAttempt();
        try {
            $response = $this->client->send($request, $options + $timeouts);
        } catch (Throwable $failure) {
            $context = $failure instanceof ConnectException || $failure instanceof RequestException
                ? $failure->getHandlerContext()
                : [];
            $this->monitor->endAttempt(null, $failure, $context['errno'] ?? null, !empty($context['request_size']));
            throw $failure;
        }
        $this->monitor->endAttempt($response->getStatusCode());
        return $response;
    }
}
