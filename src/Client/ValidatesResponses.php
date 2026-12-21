<?php

namespace Lowell\EsQueryBuilder\Client;

use JsonException;
use RuntimeException;
use UnexpectedValueException;

/** @internal 保证有状态的请求拿到可解析的同步响应。 */
trait ValidatesResponses
{
    /** SDK 8/9 的 asArray() 会将超出 PHP 整数范围的 unsigned_long 排序值转为浮点。 */
    private static function decodeResponse(object $response): mixed
    {
        $hasArray = method_exists($response, 'asArray');
        if (!method_exists($response, 'asString')) {
            return $hasArray ? $response->asArray() : $response;
        }
        // HTTP 层已经完成解压。CSV、NDJSON 等仍使用 SDK 对应的反序列化器。
        if ($hasArray && method_exists($response, 'getHeaderLine')) {
            $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));
            if (!in_array($type, ['application/json', 'application/vnd.elasticsearch+json'], true)) {
                return $response->asArray();
            }
        }
        try {
            return json_decode($response->asString(), true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            if (!$hasArray) {
                throw $error;
            }
            // 无效 JSON 由 SDK 抛出相应版本的解析异常。
            return $response->asArray();
        }
    }

    private function requireResponse(mixed $response): array
    {
        if (is_object($response)) {
            if (method_exists($response, 'getStatusCode')) {
                $this->assertSuccessStatus($response->getStatusCode());
            }
            $response = self::decodeResponse($response);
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
