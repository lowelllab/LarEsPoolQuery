<?php

namespace Lowell\EsQueryBuilder\Contracts;

/**
 * 独立的文档操作能力。参数采用官方客户端的格式，结果统一为数组或布尔值。
 */
interface DocumentClientInterface
{
    public function index(array $params): array;

    public function create(array $params): array;

    public function get(array $params): array;

    public function exists(array $params): bool;

    public function update(array $params): array;

    public function delete(array $params): array;

    public function updateByQuery(array $params): array;

    public function deleteByQuery(array $params): array;

    /** 返回完整的批量响应，包括每条操作的执行结果。 */
    public function bulk(array $params): array;
}
