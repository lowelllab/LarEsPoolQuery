<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Client;

use Elasticsearch\Common\Exceptions\Serializer\JsonErrorException;
use Elasticsearch\Serializers\SmartSerializer;
use JsonException;

/**
 * 7.17 在连接层已将响应解码成数组。自建 SDK 客户端时也可传给 ClientBuilder::setSerializer()。
 */
final class Elasticsearch7Serializer extends SmartSerializer
{
    public function deserialize(?string $data, array $headers)
    {
        if ($data === null || $data === '' || stripos($headers['content_type'] ?? 'json', 'json') === false) {
            return parent::deserialize($data, $headers);
        }

        try {
            return json_decode($data, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            // 保留官方异常类型。不能让 SDK 通过改写转义符重新解析出失真的字段和排序值。
            throw new JsonErrorException($error->getCode(), $data, []);
        }
    }
}
