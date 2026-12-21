<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Advanced\Capabilities;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Advanced\QueryLanguages;
use Lowell\EsQueryBuilder\Advanced\VectorSearch;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Client\PsrHttpClientFactory;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Pagination\PaginationContext;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

// 仅安装生产组件。默认离线，真实读写需要明确传入 --live 及测试环境变量。
if (InstalledVersions::isInstalled('laravel/framework') || InstalledVersions::isInstalled('orchestra/testbench')) {
    throw new RuntimeException('This check needs a minimal Illuminate installation without Laravel or Testbench.');
}
$version = InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch');
$major = (int) InstalledVersions::getVersion('elasticsearch/elasticsearch');
$live = in_array('--live', $argv, true);
if ($live && (!filter_var(getenv('ES_INTEGRATION'), FILTER_VALIDATE_BOOLEAN)
    || !getenv('ES_PASSWORD') || !getenv('ES_HOSTS'))) {
    throw new RuntimeException('Live smoke tests require ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD.');
}
$searches = 0;
$client = EsClientFactory::fromConfig([
    'hosts' => $live ? array_map('trim', explode(',', getenv('ES_HOSTS'))) : ['http://127.0.0.1:9200'],
    'username' => $live ? (getenv('ES_USERNAME') ?: 'elastic') : null,
    'password' => $live ? getenv('ES_PASSWORD') : null,
    'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
    'node_pool' => ['resurrect' => true, 'sniff_interval' => !$live && $major >= 8 ? 60 : 0],
    'observability' => ['observer' => static function (array $event) use (&$searches): void {
        if ($event['type'] === 'request' && $event['operation'] === 'search') {
            ++$searches;
        }
    }],
]);
if (EsClientFactory::sdkMajor($client) !== $major
    || get_class(EsClientFactory::wrap($client->raw())) !== get_class($client)) {
    throw new RuntimeException("Unexpected adapter for elasticsearch-php {$version}");
}
if ($major >= 8) {
    PsrHttpClientFactory::make(true);
    PsrHttpClientFactory::make(false, 2.0);
}
new DocumentManager($client);
$bulk = new BulkManager($client);
$indices = new IndexManager($client);
new AliasManager($client);
$capabilities = new Capabilities($client);
new PointInTime($client, $capabilities);
new QueryLanguages($client, $capabilities);
new VectorSearch($client, $capabilities);
foreach ([QueryBuilder::class, EsQueryBuilderIntegrated::class] as $builder) {
    $preview = new $builder($client, 'preview', ['skip_bootstrap' => true]);
    $preview->where(fn ($group) => $group->where('active', 'term', true));
    if ($preview->newQuery()::class !== $builder || $preview->queryStats()['term_count'] !== 1
        || !str_contains($preview->toDslJson(), '"active":true')) {
        throw new RuntimeException("Cannot build a standalone query with {$builder}.");
    }
}
printf("Runtime OK: elasticsearch-php %s, Illuminate %s, %s\n",
    $version, InstalledVersions::getPrettyVersion('illuminate/support'), get_class($client));
if (!$live) {
    return;
}

$server = $client->info()['version']['number'] ?? '';
if ((int) $server !== $major || (getenv('ES_TEST_SERVER_VERSION') && getenv('ES_TEST_SERVER_VERSION') !== $server)) {
    throw new RuntimeException("Unexpected Elasticsearch version {$server} for SDK {$version}.");
}
$index = 'lowell_esqb_test_runtime_' . bin2hex(random_bytes(10));
$indices->create($index, [
    'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
    'mappings' => ['properties' => ['rank' => ['type' => 'integer'], 'active' => ['type' => 'boolean']]],
]);
try {
    $written = $bulk->indexMany($index, [
        ['id' => 'a', 'document' => ['rank' => 1, 'active' => true]],
        ['id' => 'b', 'document' => ['rank' => 2, 'active' => true]],
        ['id' => 'c', 'document' => ['rank' => 3, 'active' => false]],
    ], ['require_physical_index' => true, 'refresh' => true], 2);
    if ($written['succeeded'] !== 3 || $written['errors']) {
        throw new RuntimeException('Standalone bulk write failed.');
    }
    $query = (new QueryBuilder($client, $index))->where('active', 'term', true)->orderBy('rank', 'asc');
    if (!$query->getHealth() || $query->count() !== 2 || $query->find('c') !== null
        || $query->find('a')?->get('rank') !== 1 || $query->get()->pluck('rank')->all() !== [1, 2]
        || (clone $query)->withCache()->get()->pluck('rank')->all() !== [1, 2]) {
        throw new RuntimeException('Standalone query or cache fallback failed.');
    }
    $page = $query->paginate(1, 2);
    $simple = $query->simplePaginate(1, 1);
    $first = $query->cursorPaginate(1);
    if ($page->total() !== 2 || $page->items()[0]['rank'] !== 2 || $first->last_sort !== [1]
        || !$simple->hasMorePages() || $simple->toArray()['data'][0]['rank'] !== 1
        || !str_contains((string) $simple->nextPageUrl(), 'page=2')) {
        throw new RuntimeException('Standalone pagination failed.');
    }
    parse_str((string) parse_url($first->nextPageUrl() ?? '', PHP_URL_QUERY), $params);
    $next = (new EsQueryBuilderIntegrated($client, $index, [
        'pagination_context' => new PaginationContext('/items', $params),
    ]))->where('active', 'term', true)->orderBy('rank', 'asc')->cursorPaginate(1);
    if ($next->currentPage() !== 2 || $next->toArray()['data'][0]['rank'] !== 2 || $next->hasMorePages()) {
        throw new RuntimeException('Standalone cursor continuation failed.');
    }
    ClientCache::register($client, new Repository(new ArrayStore()));
    $cached = (clone $query)->withCache();
    $before = $searches;
    if ($cached->get()->count() !== 2 || $cached->get()->count() !== 2 || $searches !== $before + 1) {
        throw new RuntimeException('The injected cache did not serve the second read.');
    }
    $bulk->deleteMany($index, ['a'], ['refresh' => true, 'require_physical_index' => true]);
    if ($cached->get()->pluck('rank')->all() !== [2] || $searches !== $before + 2) {
        throw new RuntimeException('Bulk did not invalidate the injected cache.');
    }
    printf("Live runtime OK: Elasticsearch %s, physical bulk, filtered reads, pagination, cache hit and invalidation\n", $server);
} finally {
    $indices->delete($index);
}
