<?php

declare(strict_types=1);

/**
 * 查询配方 — 完整链路见 examples/README.md。
 *
 * 不参与包自动加载。本地索引：lowell_esqb_e2e_product（composer test:e2e）。
 */

namespace Examples;

use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;

final class QueryRecipes
{
    /**
     * 多条件嵌套 OR（扁平 should）。
     *
     * A) name_cn 匹配「蓝色」或「桌」
     * B) nested product_param.value_cn 含「橡木」
     * C) 同一 nested 元素：name_cn==长度 AND value_cn==120
     */
    public static function nestedOrQuery(EsQueryBuilderIntegrated $qb): EsQueryBuilderIntegrated
    {
        return $qb
            ->whereNull('deleted_at', 'filter')
            ->orWhere('name_cn', 'match', '蓝色')
            ->orWhere('name_cn', 'match', '桌')
            ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
                $n->where('value_cn', 'match', '橡木');
            }, 'should')
            ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
                $n->where('name_cn.keyword', '长度')
                    ->where('value_cn.keyword', '120');
            }, 'should')
            ->minimumShouldMatch(1)
            ->orderBy('id', 'asc');
    }

    /**
     * 多条件逐层 filter 精确查找。E2E 预期：P-CHAIR-001
     */
    public static function layeredExactFilter(EsQueryBuilderIntegrated $qb): EsQueryBuilderIntegrated
    {
        return $qb
            ->whereNull('deleted_at', 'filter')
            ->where('status', '=', 1, 'filter')
            ->where('basic_dept_id', '=', 10, 'filter')
            ->where('group', '=', 'B', 'filter')
            ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
                $n->where('name_cn.keyword', '=', '颜色', 'filter')
                    ->where('value_cn.keyword', '=', '蓝色', 'filter');
            }, 'filter')
            ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
                $n->where('name_cn.keyword', '=', '材质', 'filter')
                    ->where('value_cn.keyword', '=', '实木', 'filter');
            }, 'filter')
            ->where('category_id', '=', 100, 'filter')
            ->orderBy('id', 'asc');
    }

    /**
     * 多条件模糊 OR（搜索框）。
     */
    public static function fuzzyMultiOr(EsQueryBuilderIntegrated $qb): EsQueryBuilderIntegrated
    {
        return $qb
            ->whereNull('deleted_at', 'filter')
            ->where('status', '=', 1, 'filter')
            ->orWhere('name_cn', 'match', ['query' => '沙发 红', 'operator' => 'or'])
            ->orWhere('name_en', 'match', ['query' => 'sofa red', 'operator' => 'or'])
            ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
                $n->where('value_cn', 'match', '布艺');
            }, 'should')
            ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
                $n->where('value_cn', 'match', '红色');
            }, 'should')
            ->minimumShouldMatch(1)
            ->orderBy('id', 'asc');
    }

    /**
     * 多条件模糊 AND（逐层收窄）。
     */
    public static function fuzzyMultiAnd(EsQueryBuilderIntegrated $qb): EsQueryBuilderIntegrated
    {
        return $qb
            ->whereNull('deleted_at', 'filter')
            ->where('status', '=', 1, 'filter')
            ->where('name_cn', 'match', '沙发')
            ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
                $n->where('value_cn', 'match', '布艺');
            })
            ->orderBy('id', 'asc');
    }

    /**
     * keyword 前缀 + 名称 match。
     */
    public static function wildcardPrefixPlusMatch(EsQueryBuilderIntegrated $qb): EsQueryBuilderIntegrated
    {
        return $qb
            ->whereNull('deleted_at', 'filter')
            ->where('status', '=', 1, 'filter')
            ->where('uniqid.keyword', 'like', 'P-SOFA%', 'filter')
            ->where('name_cn', 'match', '沙发')
            ->orderBy('id', 'asc');
    }
}
