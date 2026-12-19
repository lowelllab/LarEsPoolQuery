<?php

namespace Lowell\EsQueryBuilder;

use Lowell\EsQueryBuilder\Query\QueryBuilder;

/**
 * 兼容现有应用的入口，与 QueryBuilder 共用查询实现。
 * 保留闭包和 newQuery() 返回的旧类类型，兼容已有的参数类型声明。
 */
class EsQueryBuilderIntegrated extends QueryBuilder
{
    protected function createChildQuery(array $config): self
    {
        return new self($this->client, $this->index, $config);
    }
}
