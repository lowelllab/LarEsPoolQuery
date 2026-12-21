<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Pagination\PaginationContext;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require __DIR__ . '/vendor/autoload.php';

// 只允许使用宿主安装的包。即使仓库根目录已有完整 Laravel 开发环境也不能借用。
$path = __DIR__ . '/vendor/lowell/laravel-es-query-builder';
if (InstalledVersions::getRootPackage()['name'] !== 'lowell/es-query-builder-consumer'
    || is_link($path) || realpath((string) InstalledVersions::getInstallPath('lowell/laravel-es-query-builder')) !== $path
    || (new ReflectionClass(QueryBuilder::class))->getFileName() !== $path . '/src/Query/QueryBuilder.php'
    || !is_file($path . '/config/elasticsearch.php')) {
    throw new RuntimeException('The consumer did not install an independent copy of the package.');
}
foreach (['laravel/framework', 'orchestra/testbench', 'phpunit/phpunit', 'mockery/mockery'] as $dev) {
    if (InstalledVersions::isInstalled($dev)) {
        throw new RuntimeException("Unexpected development package: {$dev}.");
    }
}

$live = ($argv[1] ?? null) === '--live';
if ($argc !== ($live ? 2 : 1)) {
    throw new InvalidArgumentException('Usage: php check.php [--live]');
}
$hosts = $live ? array_map('trim', explode(',', (string) getenv('ES_HOSTS'))) : ['http://127.0.0.1:9200'];
if ($live && (getenv('ES_INTEGRATION') !== '1' || in_array('', $hosts, true) || !getenv('ES_PASSWORD'))) {
    throw new RuntimeException('Live consumer tests require ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD.');
}

$searches = 0;
$client = EsClientFactory::fromConfig([
    'hosts' => $hosts,
    'username' => $live ? (getenv('ES_USERNAME') ?: 'elastic') : null,
    'password' => $live ? getenv('ES_PASSWORD') : null,
    'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
    'cache_repository' => new Repository(new ArrayStore()),
    'observability' => ['observer' => static function (array $event) use (&$searches): void {
        if ($event['type'] === 'request' && $event['operation'] === 'search') {
            ++$searches;
        }
    }],
]);
$major = (int) InstalledVersions::getVersion('elasticsearch/elasticsearch');
$preview = new EsQueryBuilderIntegrated($client, 'preview', ['skip_bootstrap' => true]);
if ($major !== EsClientFactory::sdkMajor($client) || $preview->whereIn('rank', [1, 2])->queryStats()['terms_values'] !== 2) {
    throw new RuntimeException('Consumer SDK selection or query compilation failed.');
}
printf("Consumer installed SDK %s and Illuminate %s without framework or dev dependencies.\n",
    InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch'), InstalledVersions::getPrettyVersion('illuminate/support'));
if (!$live) {
    return;
}

$version = $client->info()['version']['number'] ?? '';
if ((int) $version !== $major || (getenv('ES_TEST_SERVER_VERSION') && getenv('ES_TEST_SERVER_VERSION') !== $version)) {
    throw new RuntimeException('Unexpected Elasticsearch server version.');
}
$index = 'lowell_esqb_test_consumer_' . bin2hex(random_bytes(10));
$indices = new IndexManager($client);
$documents = new DocumentManager($client, defaultRefresh: true);
$indices->create($index, [
    'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
    'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
]);
try {
    $documents->create($index, 'a', ['rank' => 1]);
    $documents->create($index, 'b', ['rank' => 2]);
    $query = (new QueryBuilder($client, $index, [
        'pagination_context' => new PaginationContext('/items', ['page' => '2']),
    ]))->orderBy('rank')->withCache();
    $read = static fn () => $query->get()->pluck('rank')->all();
    if ($read() !== [1, 2] || $read() !== [1, 2] || $searches !== 1) {
        throw new RuntimeException('Consumer cache miss or invalid initial read.');
    }
    $page = $query->paginate(1);
    if ($page->total() !== 2 || $page->items()[0]['_id'] !== 'b' || $page->previousPageUrl() !== '/items?page=1') {
        throw new RuntimeException('Consumer pagination failed.');
    }
    $documents->update($index, 'a', ['rank' => 3]);
    $simple = $query->simplePaginate(1, 1);
    if ($read() !== [2, 3] || $query->paginate(1)->items()[0]['_id'] !== 'a'
        || !$simple->hasMorePages() || $simple->items()[0]['_id'] !== 'b') {
        throw new RuntimeException('Consumer update or pagination cache invalidation failed.');
    }
    $documents->delete($index, 'b');
    if ($documents->exists($index, 'b') || $read() !== [3] || $query->paginate(1)->total() !== 1) {
        throw new RuntimeException('Consumer delete or query cache invalidation failed.');
    }
} finally {
    $indices->delete($index);
}
printf("Live consumer OK on Elasticsearch %s. CRUD, cache invalidation and pagination passed.\n", $version);
