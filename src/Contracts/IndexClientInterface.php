<?php

namespace Lowell\EsQueryBuilder\Contracts;

/**
 * 独立的索引和别名管理能力。参数采用官方客户端 indices 命名空间的格式。
 */
interface IndexClientInterface
{
    public function indexExists(array $params): bool;

    public function createIndex(array $params): array;

    public function getIndex(array $params): array;

    public function deleteIndex(array $params): array;

    public function refreshIndex(array $params): array;

    public function getMapping(array $params): array;

    public function putMapping(array $params): array;

    public function getSettings(array $params): array;

    public function putSettings(array $params): array;

    public function aliasExists(array $params): bool;

    public function getAlias(array $params): array;

    public function updateAliases(array $params): array;
}
