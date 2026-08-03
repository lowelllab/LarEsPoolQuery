<?php

declare(strict_types=1);

namespace Examples;

/**
 * MySQL 行 → ES 文档（宽表 / nested）。
 *
 * 对应关系：
 *   esqb_product.group_key  → document.group
 *   esqb_product_param.*     → document.product_param[] (nested)
 *   esqb_product_attr.*      → document.product_attr[] (nested)
 *   esqb_product_price.*     → document.prices[] (nested, sales_price→salesPrice)
 */
final class ProductDocument
{
    /**
     * @param array{
     *   id:int|string,
     *   uniqid:string,
     *   parent_uniqid:?string,
     *   name_cn:string,
     *   name_en:?string,
     *   status:int,
     *   basic_dept_id:int,
     *   category_id:int,
     *   supply_info:?string,
     *   supply_uniqid:?string,
     *   group_key:string,
     *   deleted_at:?string,
     *   created_at:string
     * } $product  esqb_product 一行
     * @param list<array{type:int,name_cn:string,value_cn:?string,value_en:?string}> $params
     * @param list<array{name_cn:string,options_cn:array|string,options_en:array|string}> $attrs
     * @param list<array{profit:float|string,sales_price?:float|string,salesPrice?:float|string}> $prices
     */
    public static function fromMysql(array $product, array $params = [], array $attrs = [], array $prices = []): array
    {
        return [
            'id' => (int) $product['id'],
            'uniqid' => $product['uniqid'],
            'parent_uniqid' => $product['parent_uniqid'] ?? null,
            'name_cn' => $product['name_cn'],
            'name_en' => $product['name_en'] ?? null,
            'status' => (int) $product['status'],
            'basic_dept_id' => (int) $product['basic_dept_id'],
            'category_id' => (int) $product['category_id'],
            'supply_info' => $product['supply_info'] ?? null,
            'supply_uniqid' => $product['supply_uniqid'] ?? null,
            'group' => $product['group_key'],
            'deleted_at' => $product['deleted_at'] ?? null,
            'created_at' => $product['created_at'],
            'product_param' => array_map(static function (array $p): array {
                return [
                    'type' => (int) $p['type'],
                    'name_cn' => $p['name_cn'],
                    'value_cn' => $p['value_cn'] ?? null,
                    'value_en' => $p['value_en'] ?? null,
                ];
            }, $params),
            'product_attr' => array_map(static function (array $a): array {
                return [
                    'name_cn' => $a['name_cn'],
                    'options_cn' => self::decodeJsonList($a['options_cn'] ?? []),
                    'options_en' => self::decodeJsonList($a['options_en'] ?? []),
                ];
            }, $attrs),
            'prices' => array_map(static function (array $price): array {
                return [
                    'profit' => (float) $price['profit'],
                    'salesPrice' => (float) ($price['salesPrice'] ?? $price['sales_price'] ?? 0),
                ];
            }, $prices),
        ];
    }

    /**
     * 创建索引（body 与 examples/es/index-mapping.json / e2e_product_index_body 一致）。
     *
     * @return array{settings:array,mappings:array}
     */
    public static function indexBody(): array
    {
        $path = __DIR__ . '/es/index-mapping.json';
        $json = file_get_contents($path);
        if ($json === false) {
            throw new \RuntimeException('Cannot read ' . $path);
        }
        /** @var array{settings:array,mappings:array} $body */
        $body = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        return $body;
    }

    /**
     * @param array|string $value
     * @return list<string>
     */
    private static function decodeJsonList($value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }
}
