<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\TelemetryObserver;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require __DIR__ . '/vendor/autoload.php';

const PACKAGE_NAME = 'lowell/laravel-es-query-builder';

function verify(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function checkHost(bool $live): void
{
    $manifest = json_decode(file_get_contents(__DIR__ . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $path = __DIR__ . '/vendor/' . PACKAGE_NAME;
    $source = $manifest['require'][PACKAGE_NAME];
    $reference = $manifest['extra']['expected-reference'];
    verify(InstalledVersions::getRootPackage()['name'] === 'lowell/es-query-builder-laravel-host'
        && !is_link($path) && (new ReflectionClass(QueryBuilder::class))->getFileName() === $path . '/src/Query/QueryBuilder.php'
        && !InstalledVersions::isInstalled('orchestra/testbench'), 'Expected a standalone Laravel installation.');
    if ($reference !== 'local') {
        $installed = json_decode(file_get_contents(__DIR__ . '/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
        $package = array_column($installed['packages'], null, 'name')[PACKAGE_NAME];
        verify(($package['source']['url'] ?? '') === 'https://github.com/lowelllab/LarEsPoolQuery.git'
            && InstalledVersions::getReference(PACKAGE_NAME) === $reference
            && ltrim(InstalledVersions::getPrettyVersion(PACKAGE_NAME), 'v') === ltrim($source, 'v'),
            'The installed package does not match the GitHub tag.');
        printf("GitHub tag %s installed via %s.\n", $source, $package['installation-source']);
    }
    if ($live) {
        verify(getenv('ES_INTEGRATION') === '1' && getenv('ES_HOSTS') && getenv('ES_PASSWORD'),
            'Live checks require ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD on a disposable cluster.');
    }
    foreach (['bootstrap/cache', 'config', 'storage/logs', 'storage/framework/cache/data', 'app'] as $dir) {
        if (!is_dir(__DIR__ . '/' . $dir)) {
            mkdir(__DIR__ . '/' . $dir, 0700, true);
        }
    }

    $strict = (int) Application::VERSION >= 13;
    if ($strict) {
        // 在临时宿主中明确禁用对象反序列化。保留框架的 file 驱动定义，旧版本沿用自身默认值。
        verify(file_put_contents(__DIR__ . '/config/cache.php', "<?php return ['serializable_classes' => false];\n") !== false,
            'Could not configure the host cache policy.');
    }
    $prefix = 'lowell_esqb_test_laravel_';
    $name = bin2hex(random_bytes(8));
    $index = $prefix . $name;
    // 只向 Artisan 传递测试配置。连接凭据在缓存验证后注入，不写入临时配置文件。
    $env = [
        'APP_ENV' => 'testing', 'CACHE_STORE' => 'file', 'CACHE_DRIVER' => 'file',
        'ES_INDEX_PREFIX' => $prefix, 'ES_DEFAULT_INDEX' => $name, 'ES_CACHE_ENABLED' => 'true',
        'ES_WRITE_REFRESH' => 'true', 'ES_SKIP_BOOTSTRAP' => $live ? 'false' : 'true',
    ];
    foreach ([['package:discover'], ['vendor:publish', '--tag=es-query-builder-config', '--force'], ['config:cache']] as $args) {
        $command = proc_open([PHP_BINARY, 'artisan', ...$args, '--no-interaction'], [STDIN, STDOUT, STDERR], $pipes, __DIR__, $env);
        verify(is_resource($command) && proc_close($command) === 0, 'Artisan failed: ' . $args[0]);
    }
    foreach (['elasticsearch.php', 'es-fields.php'] as $file) {
        verify(is_file(__DIR__ . '/config/' . $file)
            && file_get_contents(__DIR__ . '/config/' . $file) === file_get_contents($path . '/config/' . $file),
            'Package configuration was not published correctly.');
    }

    // 启动当前进程时没有 Artisan 的随机索引环境变量，只有真正加载缓存才能拿到它。
    $app = require __DIR__ . '/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    verify($app->configurationIsCached() && config('elasticsearch.default_index') === $name
        && config('elasticsearch.query_builder.cache_enabled') === true && is_array(config('es-fields.products')),
        'The application did not load the cached package configuration.');
    verify(in_array(EsQueryBuilderServiceProvider::class, $app->make(PackageManifest::class)->providers(), true)
        && $app->providerIsLoaded(EsQueryBuilderServiceProvider::class), 'Laravel did not discover the service provider.');
    verify($app['cache']->store()->getStore() instanceof FileStore
        && (!$strict || config('cache.serializable_classes') === false), 'Unexpected file cache or class policy.');
    printf("Laravel file cache, serializable_classes=%s.\n", json_encode(config('cache.serializable_classes')));

    if ($live) {
        config([
            'elasticsearch.client.hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
            'elasticsearch.client.username' => getenv('ES_USERNAME') ?: 'elastic',
            'elasticsearch.client.password' => getenv('ES_PASSWORD'),
            'elasticsearch.client.ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
        ]);
    }
    $observer = new class implements TelemetryObserver {
        public int $searches = 0;
        public int $pageHits = 0;
        public function __invoke(array $event): void
        {
            if ($event['type'] === 'request' && $event['operation'] === 'search') {
                ++$this->searches;
            }
            if ($event['operation'] === 'cache.paginate' && $event['outcome'] === 'hit') {
                ++$this->pageHits;
            }
        }
    };
    $app->instance(TelemetryObserver::class, $observer);
    $client = $app->make(EsClientInterface::class);
    $major = (int) InstalledVersions::getVersion('elasticsearch/elasticsearch');
    verify($client === $app->make(EsClientInterface::class) && EsClientFactory::sdkMajor($client) === $major,
        'Unexpected client instance or SDK.');
    printf("PHP %s, Laravel %s, SDK %s, package %s (%s): discovery, publish and config cache OK.\n",
        PHP_VERSION, Application::VERSION, InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch'), $source, $reference);
    if (!$live) {
        verify($app->make(QueryBuilder::class)->getCurrentIndex() === $index
            && $app->make(EsQueryBuilderIntegrated::class)->getCurrentIndex() === $index, 'Incorrect default index.');
        return;
    }
    $version = $client->info()['version']['number'] ?? '';
    verify((int) $version === $major && (!getenv('ES_TEST_SERVER_VERSION') || getenv('ES_TEST_SERVER_VERSION') === $version),
        'Unexpected Elasticsearch server version.');
    $indices = $app->make(IndexManager::class);
    $docs = $app->make(DocumentManager::class);
    $indices->create($index, [
        'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
        'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
    ]);
    try {
        $docs->create($index, 'a', ['rank' => 1]);
        $docs->create($index, 'b', ['rank' => 2]);
        $query = $app->make(QueryBuilder::class)->orderBy('rank');
        $read = static fn () => $query->get()->pluck('_id')->all();
        verify($read() === ['a', 'b'] && $read() === ['a', 'b'] && $observer->searches === 1,
            'Failed to read both IDs or reuse cached results.');
        $docs->update($index, 'a', ['rank' => 3]);
        verify($read() === ['b', 'a'] && $observer->searches === 2, 'Update did not invalidate results.');
        for ($i = 0; $i < 2; ++$i) {
            $page = $query->paginate(1, 1);
            verify($page->total() === 2 && $page->items()[0]['_id'] === 'b', 'Invalid cached page.');
        }
        verify($observer->pageHits === 1, 'Expected one pagination hit from the file cache.');
        $docs->delete($index, 'b');
        verify($read() === ['a'] && $query->paginate(1, 1)->total() === 1
            && $app->make(EsQueryBuilderIntegrated::class)->count() === 1,
            'Delete or integrated builder failed.');
    } finally {
        $indices->delete($index);
    }
    printf("Elasticsearch %s: Laravel CRUD, cache hits and invalidation OK.\n", $version);
}

try {
    $live = ($argv[1] ?? null) === '--live';
    verify($argc === ($live ? 2 : 1), 'Usage: php check.php [--live]');
    checkHost($live);
} catch (Throwable $error) {
    // Laravel 的全局异常处理器可能打印错误后仍使 CLI 以成功状态退出。
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
