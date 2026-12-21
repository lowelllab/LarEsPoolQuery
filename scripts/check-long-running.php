<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

// 在同一 Laravel 容器中连续处理请求，模拟队列或 Octane 的作用域切换。仅用于隔离测试集群。
if (getenv('ES_INTEGRATION') !== '1' || !getenv('ES_PASSWORD') || !getenv('ES_HOSTS')) {
    throw new RuntimeException('Set ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD for a disposable test cluster.');
}
$jobs = filter_var($argv[1] ?? 500, FILTER_VALIDATE_INT, ['options' => ['min_range' => 100, 'max_range' => 10000]]);
if ($jobs === false || !class_exists(Application::class)) {
    throw new RuntimeException('Install Laravel with dev dependencies and pass a request count between 100 and 10000.');
}

$alias = 'lowell_esqb_test_worker_' . bin2hex(random_bytes(8));
$events = [];
$connection = [
    'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
    'cache_repository' => new Repository(new ArrayStore()),
    'observability' => ['observer' => static function (array $event) use (&$events): void {
        $key = $event['operation'] . '.' . $event['outcome'];
        $events[$key] = ($events[$key] ?? 0) + 1;
    }],
];
$app = new Application(dirname(__DIR__));
Facade::setFacadeApplication($app);
$app->instance('config', new Config(['elasticsearch' => [
    'client' => $connection, 'default_index' => $alias, 'prefix' => '',
    'query_builder' => ['cache_enabled' => true, 'cache_strategy' => 'long'],
]]));
$app->register(EsQueryBuilderServiceProvider::class);
$client = $app->make(EsClientInterface::class);
$server = $client->info()['version']['number'] ?? '';
if ((int) $server !== EsClientFactory::sdkMajor($client)
    || (getenv('ES_TEST_SERVER_VERSION') && getenv('ES_TEST_SERVER_VERSION') !== $server)) {
    throw new RuntimeException('Unexpected Elasticsearch or SDK version.');
}
$indices = $app->make(IndexManager::class);
$aliases = $app->make(AliasManager::class);
$created = [];
$live = new WeakMap();

$handle = static function (int $sequence, int $generation) use ($app, $client, $live): void {
    $tenant = intdiv($sequence, 2) % 2 === 0 ? 'alpha' : 'beta';
    $page = $sequence % 2 + 1;
    $request = Request::create("/catalog/{$tenant}", 'GET', ['page' => $page, 'seq' => $sequence]);
    $app->instance('request', $request);
    $app['config']->set('elasticsearch.query_builder.cache_scope', $tenant);
    try {
        $query = $app->make($page === 1 ? QueryBuilder::class : EsQueryBuilderIntegrated::class);
        $live[$query] = $live[$request] = true;
        if ($client !== $app->make(EsClientInterface::class) || !$query->getHealth()) {
            throw new RuntimeException('Worker client changed or version probe failed.');
        }

        // 公开字段的查询对两个作用域相同。每个作用域都必须经历独立的冷读和缓存命中。
        if ($query->get(['rank'])->count() !== 4) {
            throw new RuntimeException('A previous request changed the public query.');
        }
        // 租户授权始终显式过滤。别名从 keyword 切到 text 后，只有重新加载映射才能匹配 Blue Sky。
        $query->where('tenant', 'term', $tenant, 'filter')->where('title', 'Blue')->orderBy('rank');
        $result = $query->paginate(1, null, ['tenant', 'generation', 'rank as slot']);
        $row = $result->items()[0] ?? [];
        if ($result->total() !== 2 || $result->currentPage() !== $page || ($row['tenant'] ?? null) !== $tenant
            || ($row['generation'] ?? null) !== $generation || ($row['slot'] ?? null) !== $page || isset($row['rank'])) {
            throw new RuntimeException("Invalid filtered page, mapping or projection at request {$sequence}.");
        }
        $url = $page === 1 ? $result->nextPageUrl() : $result->previousPageUrl();
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $params);
        if (parse_url((string) $url, PHP_URL_PATH) !== "/catalog/{$tenant}"
            || ($params['seq'] ?? null) !== (string) $sequence || ($params['page'] ?? null) !== (string) (3 - $page)) {
            throw new RuntimeException('Cached data reused the wrong request URL.');
        }
    } finally {
        $app->forgetScopedInstances();
        $app->forgetInstance('request');
    }
};

try {
    foreach ([1 => 'keyword', 2 => 'text'] as $generation => $type) {
        $target = $alias . '_' . $generation;
        $indices->create($target, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'tenant' => ['type' => 'keyword'], 'generation' => ['type' => 'integer'],
                'rank' => ['type' => 'integer'], 'title' => ['type' => $type],
            ]],
        ]);
        $created[$generation] = $target;
        $rows = [];
        foreach (['alpha', 'beta'] as $tenant) {
            foreach ([1, 2] as $rank) {
                $rows[] = ['id' => $tenant . $rank, 'document' => [
                    'tenant' => $tenant, 'generation' => $generation, 'rank' => $rank,
                    'title' => $type === 'keyword' ? 'Blue' : 'Blue Sky',
                ]];
            }
        }
        if ($app->make(BulkManager::class)->indexMany($target, $rows, ['refresh' => true])['succeeded'] !== 4) {
            throw new RuntimeException('Worker fixture incomplete.');
        }
    }
    $aliases->add($alias, $created[1]);
    for ($i = 0; $i < 20; ++$i) {
        $handle($i, 1);
    }
    if (($events['cache.get.miss'] ?? 0) !== 2 || ($events['cache.paginate.miss'] ?? 0) !== 4) {
        throw new RuntimeException('Warmup did not isolate both scopes and pages.');
    }
    $events = [];
    gc_collect_cycles();
    $start = memory_get_usage();
    memory_reset_peak_usage();
    $switch = intdiv($jobs, 2);
    for ($i = 0; $i < $jobs; ++$i) {
        if ($i === $switch) {
            $aliases->switchTo($alias, $created[2]);
        }
        // 别名切换会在 ArrayStore 中产生新一代缓存，单独记录最后四分之一个周期的稳态变化。
        if ($i === intdiv($jobs * 3, 4)) {
            gc_collect_cycles();
            $steady = memory_get_usage();
        }
        $handle(20 + $i, $i < $switch ? 1 : 2);
    }
    $peak = memory_get_peak_usage() - $start;
    gc_collect_cycles();
    $retained = memory_get_usage() - $start;
    $steadyGrowth = memory_get_usage() - $steady;
    if (count($live) !== 0) {
        throw new RuntimeException('Worker retained request or builder objects.');
    }
    // 切换后每个作用域各有一次冷读和两个不同页码的缓存未命中，其余请求必须命中。
    foreach (['cache.get' => 2, 'cache.paginate' => 4] as $key => $misses) {
        if (($events["{$key}.miss"] ?? 0) !== $misses || ($events["{$key}.hit"] ?? 0) !== $jobs - $misses) {
            throw new RuntimeException("Unexpected {$key} isolation or invalidation.");
        }
    }

    // 独立短生命周期的客户端会填充版本、映射和缓存仓库注册表。回收后这些注册表不得保留客户端。
    for ($i = 0; $i < 4; ++$i) {
        $temporary = EsClientFactory::fromConfig($connection);
        $live[$temporary] = true;
        if (!(new QueryBuilder($temporary, $alias))->getHealth()) {
            throw new RuntimeException('Temporary client unavailable.');
        }
        unset($temporary);
    }
    gc_collect_cycles();
    if (count($live) !== 0) {
        throw new RuntimeException('Temporary clients were not released.');
    }
    echo json_encode([
        'server' => $server, 'requests' => $jobs, 'warmup' => 20, 'scopes' => 2, 'alias_switches' => 1,
        'get_hits' => $events['cache.get.hit'], 'page_hits' => $events['cache.paginate.hit'],
        'peak_extra_bytes' => $peak, 'retained_bytes' => $retained, 'last_quarter_growth_bytes' => $steadyGrowth,
        'temporary_clients_released' => 4,
    ], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    foreach (array_reverse($created) as $target) {
        $indices->delete($target);
    }
}
