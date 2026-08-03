<?php

function e2e_product_fixtures(): array
{
    $now = date('Y-m-d H:i:s');
    return [
        e2e_product(1, 'P-SOFA-001', null, '红色布艺沙发', 'Red Fabric Sofa', 1, 'A', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '红色', 'value_en' => 'Red'],
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '布艺', 'value_en' => 'Fabric'],
            ['type' => 1, 'name_cn' => '长度', 'value_cn' => '200', 'value_en' => '200'],
            ['type' => 2, 'name_cn' => '展厅是否有样板', 'value_cn' => '有', 'value_en' => 'Yes'],
        ], [
            ['name_cn' => '颜色', 'options_cn' => ['红色', '米色'], 'options_en' => ['Red', 'Beige']],
        ], [['profit' => 20, 'salesPrice' => 1280], ['profit' => 25, 'salesPrice' => 1580]], $now),

        e2e_product(2, 'P-SOFA-002', 'P-SOFA-001', '红色沙发脚凳', 'Red Sofa Ottoman', 1, 'A', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '红色', 'value_en' => 'Red'],
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '布艺', 'value_en' => 'Fabric'],
        ], [], [['profit' => 15, 'salesPrice' => 320]], $now),

        e2e_product(3, 'P-CHAIR-001', null, '蓝色实木餐椅', 'Blue Wood Dining Chair', 1, 'B', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '蓝色', 'value_en' => 'Blue'],
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '实木', 'value_en' => 'Solid Wood'],
            ['type' => 1, 'name_cn' => '长度', 'value_cn' => '45', 'value_en' => '45'],
        ], [
            ['name_cn' => '颜色', 'options_cn' => ['蓝色'], 'options_en' => ['Blue']],
        ], [['profit' => 30, 'salesPrice' => 560]], $now),

        e2e_product(4, 'P-TABLE-001', null, '橡木餐桌', 'Oak Dining Table', 1, 'B', [
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '橡木', 'value_en' => 'Oak'],
            ['type' => 1, 'name_cn' => '长度', 'value_cn' => '160', 'value_en' => '160'],
        ], [], [['profit' => 18, 'salesPrice' => 2200], ['profit' => 22, 'salesPrice' => 2600]], $now),

        e2e_product(5, 'P-LAMP-001', null, '北欧落地灯', 'Nordic Floor Lamp', 1, 'C', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '黑色', 'value_en' => 'Black'],
            ['type' => 2, 'name_cn' => '展厅是否有样板', 'value_cn' => '无', 'value_en' => 'No'],
        ], [], [['profit' => 40, 'salesPrice' => 399]], $now),

        e2e_product(6, 'P-BED-001', null, '灰色布艺床', 'Grey Fabric Bed', 0, 'C', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '灰色', 'value_en' => 'Grey'],
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '布艺', 'value_en' => 'Fabric'],
        ], [], [['profit' => 12, 'salesPrice' => 3200]], $now),

        e2e_product(7, 'P-DESK-EN', null, '办公书桌 Pro', 'Office Desk Pro', 1, 'D', [
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '金属', 'value_en' => 'Metal'],
            ['type' => 1, 'name_cn' => '长度', 'value_cn' => '120', 'value_en' => '120'],
        ], [], [['profit' => 28, 'salesPrice' => 899]], $now),

        e2e_product(8, 'P-SOFA-DEL', null, '已删除绿色沙发', 'Deleted Green Sofa', 1, 'A', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '绿色', 'value_en' => 'Green'],
        ], [], [['profit' => 10, 'salesPrice' => 999]], $now, '2026-01-01 00:00:00'),

        e2e_product(9, 'YT-10086', null, '意式真皮沙发', 'Italian Leather Sofa', 1, 'A', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '棕色', 'value_en' => 'Brown'],
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '真皮', 'value_en' => 'Leather'],
            ['type' => 2, 'name_cn' => '展厅是否有样板', 'value_cn' => '是', 'value_en' => 'Yes'],
        ], [
            ['name_cn' => '材质', 'options_cn' => ['头层牛皮'], 'options_en' => ['Top Grain']],
        ], [['profit' => 35, 'salesPrice' => 8800]], $now, null, 'YT', 'YT-SKU-10086'),

        e2e_product(10, 'P-SHELF-001', null, '白色置物架', 'White Shelf', 1, 'D', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '白色', 'value_en' => 'White'],
            ['type' => 1, 'name_cn' => '长度', 'value_cn' => '80', 'value_en' => '80'],
        ], [], [['profit' => 50, 'salesPrice' => 199]], $now),

        e2e_product(11, 'P-SOFA-003', null, '米色布艺沙发组合', 'Beige Fabric Sofa Set', 1, 'A', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '米色', 'value_en' => 'Beige'],
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '布艺', 'value_en' => 'Fabric'],
            ['type' => 1, 'name_cn' => '长度', 'value_cn' => '280', 'value_en' => '280'],
        ], [], [['profit' => 20, 'salesPrice' => 4500]], $now),

        e2e_product(12, 'P-CHAIR-002', null, '黑色人体工学椅', 'Black Ergonomic Chair', 1, 'B', [
            ['type' => 1, 'name_cn' => '颜色', 'value_cn' => '黑色', 'value_en' => 'Black'],
            ['type' => 1, 'name_cn' => '材质', 'value_cn' => '网布', 'value_en' => 'Mesh'],
        ], [], [['profit' => 33, 'salesPrice' => 1299]], $now),
    ];
}

function e2e_product(
    int $id,
    string $uniqid,
    ?string $parent,
    string $nameCn,
    string $nameEn,
    int $status,
    string $group,
    array $params,
    array $attrs,
    array $prices,
    string $createdAt,
    ?string $deletedAt = null,
    ?string $supplyInfo = 'NSK',
    ?string $supplyUniqid = null
): array {
    return [
        'id' => $id,
        'uniqid' => $uniqid,
        'parent_uniqid' => $parent,
        'name_cn' => $nameCn,
        'name_en' => $nameEn,
        'status' => $status,
        'basic_dept_id' => 10,
        'category_id' => 100 + ($id % 3),
        'supply_info' => $supplyInfo,
        'supply_uniqid' => $supplyUniqid ?? $uniqid,
        'group' => $group,
        'deleted_at' => $deletedAt,
        'created_at' => $createdAt,
        'product_param' => $params,
        'product_attr' => $attrs,
        'prices' => $prices,
    ];
}

function e2e_product_index_body(): array
{
    return [
        'settings' => [
            'number_of_shards' => 1,
            'number_of_replicas' => 0,
        ],
        'mappings' => [
            'properties' => [
                'id' => ['type' => 'integer'],
                'uniqid' => [
                    'type' => 'text',
                    'fields' => ['keyword' => ['type' => 'keyword']],
                ],
                'parent_uniqid' => ['type' => 'keyword'],
                'name_cn' => ['type' => 'text'],
                'name_en' => ['type' => 'text'],
                'status' => ['type' => 'integer'],
                'basic_dept_id' => ['type' => 'integer'],
                'category_id' => ['type' => 'integer'],
                'supply_info' => ['type' => 'keyword'],
                'supply_uniqid' => ['type' => 'keyword'],
                'group' => ['type' => 'keyword'],
                'deleted_at' => ['type' => 'date', 'format' => 'yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_millis'],
                'created_at' => ['type' => 'date', 'format' => 'yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_millis'],
                'product_param' => [
                    'type' => 'nested',
                    'properties' => [
                        'type' => ['type' => 'integer'],
                        'name_cn' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]],
                        'value_cn' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]],
                        'value_en' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]],
                    ],
                ],
                'product_attr' => [
                    'type' => 'nested',
                    'properties' => [
                        'name_cn' => ['type' => 'text'],
                        'options_cn' => ['type' => 'text'],
                        'options_en' => ['type' => 'text'],
                    ],
                ],
                'prices' => [
                    'type' => 'nested',
                    'properties' => [
                        'profit' => ['type' => 'float'],
                        'salesPrice' => ['type' => 'float'],
                    ],
                ],
            ],
        ],
    ];
}
