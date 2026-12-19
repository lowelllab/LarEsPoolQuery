<?php

namespace Lowell\EsQueryBuilder\Client;

use RuntimeException;
use UnexpectedValueException;

/** @internal 保证有状态的请求拿到可解析的同步响应。 */
trait ValidatesResponses
{
    private function requireResponse(mixed $response): array
    {
        if (is_object($response)) {
            if (method_exists($response, 'getStatusCode')) {
                $this->assertSuccessStatus($response->getStatusCode());
            }
            if (method_exists($response, 'asArray')) {
                $response = $response->asArray();
            } elseif (method_exists($response, 'asString')) {
                $response = json_decode($response->asString(), true, 512, JSON_THROW_ON_ERROR);
            }
        }
        if (!is_array($response) || $response === []) {
            throw new UnexpectedValueException('Expected a non-empty Elasticsearch response.');
        }
        // 客户端配置忽略 HTTP 异常时，服务端也可能直接返回错误体。
        if (isset($response['error']) && is_int($response['status'] ?? null)) {
            $this->assertSuccessStatus($response['status']);
        }
        return $response;
    }

    private function assertSuccessStatus(int $status): void
    {
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Elasticsearch returned HTTP {$status}.", $status);
        }
    }
}
