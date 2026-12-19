<?php

declare(strict_types=1);

/**
 * 多条件逐层 filter 精确查找：全部走 filter（不计分），nested 内用 keyword/term。
 *
 * 逐层意图（AND）：
 *  L1 软删 + 上架
 *  L2 部门 / 分组
 *  L3 nested 参数对：颜色=蓝色、材质=实木（各一层 nested）
 *  L4 类目
 *
 * 预期命中：P-CHAIR-001（蓝色实木餐椅）
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/load-env.php';

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider;
use Orchestra\Testbench\Foundation\Application as TestbenchApplication;

$app = TestbenchApplication::create(
    dirname(__DIR__) . '/vendor/orchestra/testbench-core/laravel',
    null,
    [
        'extra' => [
            'providers' => [EsQueryBuilderServiceProvider::class],
        ],
    ]
);

$app['config']->set('elasticsearch.query_builder.cache_enabled', false);
$app['config']->set('elasticsearch.query_builder.log_queries', false);
$app['config']->set('cache.default', 'array');

$index = getenv('ES_DEFAULT_INDEX') ?: 'lowell_esqb_e2e_product';
$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => false,
]);

EsQueryBuilderIntegrated::clearMappingCache($index);
$qb = new EsQueryBuilderIntegrated($client, $index, [
    'cache_enabled' => false,
    'log_queries' => false,
    'throw_exceptions' => true,
]);

$qb
    // L1
    ->whereNull('deleted_at', 'filter')
    ->where('status', '=', 1, 'filter')
    // L2
    ->where('basic_dept_id', '=', 10, 'filter')
    ->where('group', '=', 'B', 'filter') // mapping 已是 keyword，勿再加 .keyword
    // L3：每个参数对单独一层 nested，保证「名-值」落在同一 nested 元素上
    ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
        $n->where('name_cn.keyword', '=', '颜色', 'filter')
            ->where('value_cn.keyword', '=', '蓝色', 'filter');
    }, 'filter')
    ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
        $n->where('name_cn.keyword', '=', '材质', 'filter')
            ->where('value_cn.keyword', '=', '实木', 'filter');
    }, 'filter')
    // L4：id=3 → category_id = 100 + (3 % 3) = 100
    ->where('category_id', '=', 100, 'filter')
    ->orderBy('id', 'asc')
    ->take(20);

echo "========== Layered filter exact DSL ==========\n";
echo $qb->toSql(), "\n\n";

$t0 = microtime(true);
$rows = $qb->get();
$ms = round((microtime(true) - $t0) * 1000, 2);

echo "Hits={$rows->count()} time={$ms}ms\n";
foreach ($rows as $row) {
    echo sprintf(
        "- id=%s uniqid=%s name_cn=%s group=%s category_id=%s\n",
        $row['id'] ?? '',
        $row['uniqid'] ?? '',
        $row['name_cn'] ?? '',
        $row['group'] ?? '',
        $row['category_id'] ?? ''
    );
}

$validate = $client->raw()->indices()->validateQuery([
    'index' => $index,
    'body' => ['query' => json_decode($qb->toSql(), true)['query']],
    'explain' => true,
]);
$validate = is_array($validate) ? $validate : $validate->asArray();

echo "\n========== validate/query ==========\n";
echo json_encode($validate, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
