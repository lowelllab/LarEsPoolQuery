<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Client;

use Elasticsearch\Client as LegacyClient;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\Telemetry;

/** @internal 覆盖所有适配器端点，保留外部 SDK 的配置和原有的异常类型。 */
trait MonitorsRequests
{
    public function __construct(private object $client, private ?RequestMonitor $monitor = null)
    {
        if ($monitor !== null) {
            Telemetry::register($this, $monitor->telemetry);
        }
    }

    public function raw(): object
    {
        return $this->client;
    }

    private function execute(string $operation, callable $request, mixed $queryBody = null): array|bool
    {
        try {
            return $this->monitor === null
                ? $request()
                : $this->monitor->run($operation, $request, Telemetry::forClient($this), $queryBody);
        } finally {
            // 7.17 只在收到正常响应时复位计数。失败的请求不得消耗后续读取的重试额度。
            if ($this->client instanceof LegacyClient && isset($this->client->transport->retryAttempts)) {
                $this->client->transport->retryAttempts = 0;
            }
        }
    }
}
