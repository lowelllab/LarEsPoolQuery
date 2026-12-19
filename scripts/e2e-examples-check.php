<?php

declare(strict_types=1);

/**
 * 校验 examples/ 对照代码确实可跑通：MySQL 行 → ProductDocument::fromMysql → bulk → QueryRecipes。
 *
 * 与 PHPUnit 分离运行，保证 examples/ 不进包测试、不进 autoload（见 spec/global/constraints.md）。
 * 前置：先执行过 MysqlToEsE2eTest（composer test:e2e 会按顺序调用）。
 *
 * Usage: php scripts/e2e-examples-check.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/load-env.php';
require dirname(__DIR__) . '/examples/ProductDocument.php';
require dirname(__DIR__) . '/examples/QueryRecipes.php';

use Examples\ProductDocument;
use Examples\QueryRecipes;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider;
use Orchestra\Testbench\Foundation\Application as TestbenchApplication;

$failures = [];
$checks = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok   {$name}\n";
        return;
    }
    $failures[] = $name . ($detail !== '' ? " ({$detail})" : '');
    echo "  FAIL {$name}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
}

if (!filter_var(getenv('ES_INTEGRATION') ?: '0', FILTER_VALIDATE_BOOLEAN) || !getenv('ES_PASSWORD')) {
    echo "examples check skipped: ES_INTEGRATION disabled or ES_PASSWORD empty\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    echo "examples check skipped: pdo_mysql not loaded\n";
    exit(0);
}

$app = TestbenchApplication::create(
    dirname(__DIR__) . '/vendor/orchestra/testbench-core/laravel',
    null,
    ['extra' => ['providers' => [EsQueryBuilderServiceProvider::class]]]
);
$app['config']->set('cache.default', 'array');
$app['config']->set('elasticsearch.query_builder.cache_enabled', false);
$app['config']->set('elasticsearch.query_builder.log_queries', false);

try {
    $pdo = new PDO(
        sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            getenv('DB_HOST') ?: '127.0.0.1',
            getenv('DB_PORT') ?: '13306',
            getenv('DB_DATABASE') ?: 'estest'
        ),
        getenv('DB_USERNAME') ?: 'root',
        getenv('DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    echo "examples check skipped: MySQL not reachable ({$e->getMessage()})\n";
    exit(0);
}

$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => false,
]);

$index = (getenv('ES_DEFAULT_INDEX') ?: 'lowell_esqb_e2e_product') . '_examples';
$raw = $client->raw();

echo "== examples/ProductDocument + QueryRecipes against {$index} ==\n";

try {
    // 1. MySQL 行 → 文档（覆盖 group_key → group 这类列名/字段名差异）
    $products = $pdo->query('SELECT * FROM esqb_product ORDER BY id')->fetchAll();
    if ($products === []) {
        echo "examples check skipped: esqb_product empty, run composer test:e2e first\n";
        exit(0);
    }

    $paramsById = groupByProductId($pdo, 'esqb_product_param');
    $attrsById = groupByProductId($pdo, 'esqb_product_attr');
    $pricesById = groupByProductId($pdo, 'esqb_product_price');

    $docs = [];
    foreach ($products as $product) {
        $docs[] = ProductDocument::fromMysql(
            $product,
            $paramsById[$product['id']] ?? [],
            $attrsById[$product['id']] ?? [],
            $pricesById[$product['id']] ?? []
        );
    }

    $chair = null;
    foreach ($docs as $doc) {
        if ($doc['uniqid'] === 'P-CHAIR-001') {
            $chair = $doc;
        }
    }
    check('fromMysql 产出 12 条文档', count($docs) === 12, 'got ' . count($docs));
    check('group_key 映射为 group', ($chair['group'] ?? null) === 'B', var_export($chair['group'] ?? null, true));
    check('nested product_param 已装配', count($chair['product_param'] ?? []) === 3);
    check('prices.sales_price → salesPrice', isset($chair['prices'][0]['salesPrice']));

    // 2. 用 examples 的 index body 建索引并灌数
    try {
        $raw->indices()->delete(['index' => $index]);
    } catch (Throwable $e) {
        // 首次运行没有该索引
    }
    $raw->indices()->create(['index' => $index, 'body' => ProductDocument::indexBody()]);

    $body = [];
    foreach ($docs as $doc) {
        $body[] = ['index' => ['_index' => $index, '_id' => (string) $doc['id']]];
        $body[] = $doc;
    }
    $bulk = $raw->bulk(['body' => $body, 'refresh' => true]);
    // 7.17 返回数组，8.x / 9.x 返回 Elasticsearch 响应对象
    $bulk = is_object($bulk) ? $bulk->asArray() : $bulk;
    check('bulk 无错误', empty($bulk['errors']));

    // 3. QueryRecipes 全部跑通
    EsQueryBuilderIntegrated::clearMappingCache($index);
    $newQb = static fn (): EsQueryBuilderIntegrated => new EsQueryBuilderIntegrated($client, $index, [
        'cache_enabled' => false,
        'log_queries' => false,
        'throw_exceptions' => true,
    ]);

    $layered = QueryRecipes::layeredExactFilter($newQb())->take(20)->get();
    check(
        'layeredExactFilter 命中 P-CHAIR-001',
        $layered->count() === 1 && $layered->first()['uniqid'] === 'P-CHAIR-001',
        'hits=' . $layered->count()
    );

    $nestedOr = QueryRecipes::nestedOrQuery($newQb())->take(20)->get();
    check('nestedOrQuery 有命中', $nestedOr->count() > 0, 'hits=' . $nestedOr->count());

    $fuzzyOr = QueryRecipes::fuzzyMultiOr($newQb())->take(20)->get();
    check('fuzzyMultiOr 有命中', $fuzzyOr->count() > 0, 'hits=' . $fuzzyOr->count());

    $fuzzyAnd = QueryRecipes::fuzzyMultiAnd($newQb())->take(20)->get();
    check('fuzzyMultiAnd 结果不宽于 OR', $fuzzyAnd->count() <= $fuzzyOr->count());

    $prefix = QueryRecipes::wildcardPrefixPlusMatch($newQb())->take(20)->get();
    check('wildcardPrefixPlusMatch 命中沙发前缀', $prefix->count() > 0, 'hits=' . $prefix->count());

    foreach ($fuzzyAnd as $row) {
        check('fuzzyMultiAnd 结果均未软删 ' . $row['uniqid'], ($row['deleted_at'] ?? null) === null);
    }
} finally {
    try {
        $raw->indices()->delete(['index' => $index]);
    } catch (Throwable $e) {
        // 清理失败不影响结论
    }
}

echo "\n{$checks} checks, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);

/**
 * @return array<int|string, list<array<string,mixed>>>
 */
function groupByProductId(PDO $pdo, string $table): array
{
    $rows = $pdo->query("SELECT * FROM {$table} ORDER BY id")->fetchAll();
    $grouped = [];
    foreach ($rows as $row) {
        $grouped[$row['product_id']][] = $row;
    }
    return $grouped;
}
