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

    private function requireResponse(mixed $response, bool $allowEmpty = false): array
    {
        if (is_object($response)) {
            if (method_exists($response, 'getStatusCode')) {
                $this->assertSuccessStatus($response->getStatusCode());
            }
            $response = self::decodeResponse($response);
        }
        if (!is_array($response) || (!$allowEmpty && $response === [])) {
            throw new UnexpectedValueException('Expected a non-empty Elasticsearch response.');
        }
        // 客户端配置忽略 HTTP 异常时，服务端也可能直接返回错误体。
        if (isset($response['error']) && is_int($response['status'] ?? null)) {
            $this->assertSuccessStatus($response['status']);
        }
        return $response;
    }

    /** Mapping 会参与字段推断和缓存来源追踪，须在发布到共享缓存之前检查所有索引。 */
    private function requireMappingResponse(mixed $response, array $params): array
    {
        $mapping = $this->requireResponse($response, allowEmpty: true);
        // 直接调用适配器可指定响应裁剪，构建器始终读取完整 Mapping。
        if (isset($params['filter_path'])) {
            return $mapping;
        }
        if ($mapping === []) {
            // 通配符没有命中时 ES 可返回空对象。指定索引即使没有字段也应包含 mappings。
            $index = implode(',', (array) ($params['index'] ?? []));
            if ($index !== '' && $index !== '_all' && strpbrk($index, '*?') === false
                && !filter_var($params['ignore_unavailable'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new UnexpectedValueException('Missing Elasticsearch index mapping.');
            }
        }
        foreach ($mapping as $name => $metadata) {
            $definition = $metadata['mappings'] ?? null;
            if ((string) $name === '' || !is_array($definition) || ($definition !== [] && array_is_list($definition))) {
                throw new UnexpectedValueException('Invalid Elasticsearch index mapping.');
            }
            self::checkMappingFields($definition);
        }
        return $mapping;
    }

    /** 只检查构建器遍历的字段容器，保留各版本的自定义类型和其他元数据。 */
    private static function checkMappingFields(array $definition): void
    {
        foreach (['properties', 'fields'] as $key) {
            if (!array_key_exists($key, $definition)) {
                continue;
            }
            if (!is_array($definition[$key])) {
                throw new UnexpectedValueException('Invalid Elasticsearch mapping fields.');
            }
            foreach ($definition[$key] as $field) {
                if (!is_array($field)) {
                    throw new UnexpectedValueException('Invalid Elasticsearch field mapping.');
                }
                self::checkMappingFields($field);
            }
        }
    }

    private function assertSuccessStatus(int $status): void
    {
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Elasticsearch returned HTTP {$status}.", $status);
        }
    }
}
