<?php

declare(strict_types=1);

/**
 * 多条件模糊查询探针。
 *
 * 推荐形态：
 *  - filter：硬条件（软删、上架）
 *  - should + msm=1：名称 / 英文名 / nested 参数值 模糊命中任一即可
 *
 * 对照：全部 must 的「模糊 AND」——每个模糊条件都必须命中。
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

function makeBuilder($client, string $index): EsQueryBuilderIntegrated
{
    EsQueryBuilderIntegrated::clearMappingCache($index);
    return new EsQueryBuilderIntegrated($client, $index, [
        'cache_enabled' => false,
        'log_queries' => false,
        'throw_exceptions' => true,
        'force_minimum_should_match' => true,
    ]);
}

function dumpHits($rows, float $ms): void
{
    echo "Hits={$rows->count()} time={$ms}ms\n";
    foreach ($rows as $row) {
        echo sprintf("- id=%s uniqid=%s name_cn=%s\n", $row['id'] ?? '', $row['uniqid'] ?? '', $row['name_cn'] ?? '');
    }
}

// ---------- V1：filter + should 模糊 OR（搜索框推荐） ----------
$v1 = makeBuilder($client, $index);
$v1->whereNull('deleted_at', 'filter')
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
    ->orderBy('id', 'asc')
    ->take(20);

echo "========== V1 DSL (filter + fuzzy should OR) ==========\n";
echo $v1->toSql(), "\n\n";
$t0 = microtime(true);
dumpHits($v1->get(), round((microtime(true) - $t0) * 1000, 2));

// ---------- V2：模糊 AND（逐层收窄：名称含沙发 且 参数含布艺） ----------
$v2 = makeBuilder($client, $index);
$v2->whereNull('deleted_at', 'filter')
    ->where('status', '=', 1, 'filter')
    ->where('name_cn', 'match', '沙发', 'must')
    ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
        $n->where('value_cn', 'match', '布艺');
    }, 'must')
    ->orderBy('id', 'asc')
    ->take(20);

echo "\n========== V2 DSL (fuzzy AND narrow) ==========\n";
echo $v2->toSql(), "\n\n";
$t1 = microtime(true);
dumpHits($v2->get(), round((microtime(true) - $t1) * 1000, 2));

// ---------- V3：keyword 前缀 wildcard + 名称 match（勿对 text 用中间 *like*） ----------
$v3 = makeBuilder($client, $index);
$v3->whereNull('deleted_at', 'filter')
    ->where('status', '=', 1, 'filter')
    ->where('uniqid.keyword', 'like', 'P-SOFA%', 'filter')
    ->where('name_cn', 'match', '沙发', 'must')
    ->orderBy('id', 'asc')
    ->take(20);

echo "\n========== V3 DSL (wildcard like) ==========\n";
echo $v3->toSql(), "\n\n";
$t2 = microtime(true);
dumpHits($v3->get(), round((microtime(true) - $t2) * 1000, 2));

$dsl1 = json_decode($v1->toSql(), true);
$validate = $client->raw()->indices()->validateQuery([
    'index' => $index,
    'body' => ['query' => $dsl1['query']],
    'explain' => true,
]);
$validate = is_array($validate) ? $validate : $validate->asArray();

echo "\n========== V1 validate/query ==========\n";
echo json_encode($validate, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
