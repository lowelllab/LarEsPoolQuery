<?php

declare(strict_types=1);

/**
 * Probe multi-condition nested query DSL + hit results.
 *
 * Intent (OR):
 *  A) name_cn matches 蓝色 OR 桌
 *  B) nested product_param.value_cn contains 橡木
 *  C) nested product_param name_cn==长度 AND value_cn==120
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
$app['config']->set('elasticsearch.query_builder.force_minimum_should_match', true);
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

// ---------- V1: 多层闭包（容易产生多余 bool） ----------
$v1 = makeBuilder($client, $index);
$v1->where(function (EsQueryBuilderIntegrated $q) {
    $q->orWhere(function (EsQueryBuilderIntegrated $name) {
        $name->orWhere('name_cn', 'match', '蓝色')
            ->orWhere('name_cn', 'match', '桌');
    });
    $q->orWhere(function (EsQueryBuilderIntegrated $oak) {
        $oak->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
            $n->where('value_cn', 'match', '橡木');
        });
    });
    $q->orWhere(function (EsQueryBuilderIntegrated $len) {
        $len->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
            $n->where('name_cn.keyword', '长度')
                ->where('value_cn.keyword', '120');
        });
    });
})->whereNull('deleted_at', 'filter')
    ->orderBy('id', 'asc')
    ->take(20);

echo "========== V1 DSL (layered closures) ==========\n";
echo $v1->toSql(), "\n\n";
$t0 = microtime(true);
dumpHits($v1->get(), round((microtime(true) - $t0) * 1000, 2));

// ---------- V2: 顶层 should 扁平化（推荐） ----------
// 注意：有 filter 时 force_minimum_should_match 不会自动补 msm，必须显式 minimumShouldMatch(1)
$v2 = makeBuilder($client, $index);
$v2->whereNull('deleted_at', 'filter')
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
    ->orderBy('id', 'asc')
    ->take(20);

echo "\n========== V2 DSL (flat should + filter, recommended) ==========\n";
echo $v2->toSql(), "\n\n";
$t1 = microtime(true);
dumpHits($v2->get(), round((microtime(true) - $t1) * 1000, 2));

// ---------- V3: 名称合并为一条 multi-term match ----------
$v3 = makeBuilder($client, $index);
$v3->whereNull('deleted_at', 'filter')
    ->orWhere('name_cn', 'match', ['query' => '蓝色 桌', 'operator' => 'or'])
    ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
        $n->where('value_cn', 'match', '橡木');
    }, 'should')
    ->whereNested('product_param', function (EsQueryBuilderIntegrated $n) {
        $n->where('name_cn.keyword', '长度')
            ->where('value_cn.keyword', '120');
    }, 'should')
    ->minimumShouldMatch(1)
    ->orderBy('id', 'asc')
    ->take(20);

echo "\n========== V3 DSL (name merged match) ==========\n";
echo $v3->toSql(), "\n\n";
$t2 = microtime(true);
dumpHits($v3->get(), round((microtime(true) - $t2) * 1000, 2));

$dsl2 = json_decode($v2->toSql(), true);
$validate = $client->raw()->indices()->validateQuery([
    'index' => $index,
    'body' => ['query' => $dsl2['query']],
    'explain' => true,
]);
$validate = is_array($validate) ? $validate : $validate->asArray();

echo "\n========== V2 validate/query ==========\n";
echo json_encode($validate, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";

echo "\n========== Review ==========\n";
echo <<<TXT
语义核对:
- A/B/C 三者 OR → should + minimum_should_match=1
- C 的「长度 AND 120」必须在同一个 nested 内（must），否则会跨数组元素误匹配
- deleted_at 空 → filter（不计分、可缓存）

结构:
- V1 多余: where(closure) + 每个分支再 orWhere(closure)，nested 外包空 bool
- V2 推荐: 顶层 filter + should 四条（2 match + 2 nested），无多余包装
- V3: 名称侧合并为 1 条 match，should 更短

效率:
- 精确等值用 *.keyword + term；全文用 match；勿用 like/wildcard
- filter 与 should 分离；有 filter 时务必显式 minimumShouldMatch(1)
  （当前 force_minimum_should_match 在存在 filter 时不会自动补 msm）
TXT;
echo "\n";
