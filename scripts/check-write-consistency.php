<?php

declare(strict_types=1);

use Illuminate\Cache\FileStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/load-env.php';
require __DIR__ . '/bulk-unknown.php';
require __DIR__ . '/by-query-switch.php';
require __DIR__ . '/metadata-switch.php';
require __DIR__ . '/dependency-switch.php';
require __DIR__ . '/query-consistency.php';

function verifyWrite(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$store = $argv[1] ?? '';
verifyWrite(in_array($store, ['redis', 'file'], true), 'Usage: php scripts/check-write-consistency.php redis|file');
verifyWrite(getenv('ES_INTEGRATION') === '1' && getenv('ES_PASSWORD'), 'Requires a disposable test cluster.');
$prefix = $argv[2] ?? 'lowell_esqb_test_write_' . bin2hex(random_bytes(8));
verifyWrite((bool) preg_match('/^lowell_esqb_test_write_[0-9a-f]{16}$/D', $prefix), 'Invalid test prefix.');
$mode = $argv[3] ?? null;
$dir = sys_get_temp_dir() . '/' . $prefix;
$files = new Filesystem();
$app = new Container();
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Config());
$app->instance('request', Request::create('/test'));
if ($store === 'redis') {
    verifyWrite(extension_loaded('redis') && getenv('ES_TEST_REDIS_HOST'), 'Requires ext-redis and ES_TEST_REDIS_HOST.');
    $redis = new RedisManager($app, 'phpredis', ['default' => [
        'host' => getenv('ES_TEST_REDIS_HOST'), 'port' => (int) (getenv('ES_TEST_REDIS_PORT') ?: 6379),
    ]]);
    $cache = new Repository(new RedisStore($redis, $prefix . ':'));
} else {
    $cache = new Repository(new FileStore($files, $dir . '/cache'));
}
Cache::swap($cache);
$hits = 0;
$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'observability' => ['observer' => static function (array $event) use (&$hits): void {
        if ($event['operation'] === 'cache.get' && $event['outcome'] === 'hit') {
            ++$hits;
        }
    }],
]);
$indices = new IndexManager($client);
$docs = new DocumentManager($client, defaultRefresh: true);
$index = $prefix . '_outage';
$key = QueryCacheManager::indexKey($index);
$alias = $prefix . '_read';
$logs = $prefix . '_logs_';
$template = $prefix . '_template';
$settings = ['number_of_shards' => 1, 'number_of_replicas' => 0];
$job = $dir . '/repair.txt';

if ($mode !== null) {
    verifyWrite(is_dir($dir), 'Missing test directory.');
    switch ($mode) {
        case 'dynamic_update':
        case 'dynamic_index':
        case 'dynamic_bulk':
        case 'list-update':
        case 'query-reader':
            writeQueryFixtures($client, $prefix, $mode, $hits);
            break;
        case 'bulk-update':
        case 'bulk-delete':
        case 'bulk-strict-update':
        case 'bulk-strict-delete':
            writeUnknownBulk($client, $prefix, $mode);
            break;
        case 'by-update':
        case 'by-delete':
            writeDuringSwitch($client, $prefix, $mode);
            break;
        case 'mapping-race':
        case 'settings-race':
        case 'mapping-evicted':
            writeMetadata($client, $prefix, $dir, $mode);
            break;
        case 'dependency-1':
        case 'dependency-2':
        case 'dependency-3':
            readDuringDependencySwitch($client, $cache, $prefix, $dir, $mode);
            break;
        case 'implicit-single':
            $response = $docs->index($logs . '4', 4, ['rank' => 4]);
            verifyWrite($response['result'] === 'created', 'Implicit single write failed.');
            break;
        case 'implicit-bulk':
            $response = (new BulkManager($client, defaultRefresh: true))->indexMany($logs . '5', [
                ['id' => 5, 'document' => ['rank' => 5]],
            ]);
            verifyWrite(!$response['errors'] && $response['succeeded'] === 1, 'Implicit bulk write failed.');
            break;
        case 'template':
        case 'unknown':
            $id = $mode === 'template' ? 2 : 3;
            $name = $logs . $id;
            if ($mode === 'unknown') {
                // ES 确实完成创建。仅在应用端注入响应丢失与别名查询权限不足。
                $proxy = Mockery::mock(IndexClientInterface::class);
                $proxy->expects('createIndex')->once()->andReturnUsing(static function (array $params) use ($client): never {
                    $client->createIndex($params);
                    throw new RuntimeException('Lost create response.', 504);
                });
                $proxy->expects('getAlias')->once()->andThrow(new RuntimeException('No metadata.', 403));
                try {
                    (new IndexManager($proxy))->create($name, ['settings' => $settings]);
                    throw new RuntimeException('Missing original timeout.');
                } catch (RuntimeException $error) {
                    verifyWrite($error->getCode() === 504, 'Metadata failure masked the original timeout.');
                }
                Mockery::close();
            } else {
                $indices->create($name, ['settings' => $settings]);
            }
            $docs->create($name, $id, ['rank' => $id]);
            break;
        case 'outage':
        case 'auto':
            // 此处故障发生在默认仓库解析阶段，ES 与底层 Redis / FileStore 一直可用。
            $manager = new class($cache) {
                public bool $offline = true;

                public function __construct(private Repository $cache)
                {
                }

                public function store(): Repository
                {
                    return $this->offline ? throw new RuntimeException('Offline cache manager.') : $this->cache;
                }
            };
            Cache::swap($manager);
            ClientCache::onInvalidationFailure($client, static function (string $name) use ($job): void {
                file_put_contents($job, $name . "\n", FILE_APPEND | LOCK_EX);
            });
            $id = $mode === 'auto' ? 2 : 3;
            $result = $docs->create($index, $id, ['rank' => $id]);
            verifyWrite($result['result'] === 'created' && file_get_contents($job) === $index . "\n", 'Lost repair job.');
            if ($mode === 'auto') {
                $manager->offline = false;
                $query = (new QueryBuilder($client, $index))->withCache()->orderBy('rank');
                verifyWrite($query->get()->pluck('_id')->all() === ['1', '2'], 'Auto repair returned a stale hit.');
            }
            break;
        case 'repair':
            $target = trim(file_get_contents($job));
            verifyWrite($target === $index && QueryBuilder::retryCacheInvalidation($client, $target), 'Repair failed.');
            break;
        case 'invalidate':
            // 同时放行，确保慢启动的 worker 也会参与竞争。
            touch($dir . '/ready-' . getmypid());
            $deadline = hrtime(true) + 20_000_000_000;
            while (count(glob($dir . '/ready-*')) < 4) {
                verifyWrite(hrtime(true) < $deadline, 'Workers did not reach the barrier.');
                usleep(5000);
            }
            for ($i = 0; $i < 25; ++$i) {
                QueryBuilder::clearIndexCacheIn($index, $cache, $client);
            }
            break;
        default:
            throw new InvalidArgumentException('Unknown worker mode.');
    }
    exit(0);
}

$server = $client->info()['version']['number'];
verifyWrite(!getenv('ES_TEST_SERVER_VERSION') || getenv('ES_TEST_SERVER_VERSION') === $server, 'Unexpected ES version.');
echo "ES {$server} / {$store}\n";
verifyWrite(!isset($argv[2]) && mkdir($dir, 0700), 'Expected a new test directory.');
$start = static function (string $mode) use ($store, $prefix): Process {
    $process = new Process([PHP_BINARY, __FILE__, $store, $prefix, $mode]);
    $process->setTimeout(120)->start();
    return $process;
};
$join = static function (Process $process): void {
    if ($process->wait() !== 0) {
        throw new RuntimeException($process->getErrorOutput() . $process->getOutput());
    }
};
$check = static function (QueryBuilder $query, array $expected) use (&$hits): void {
    $read = static fn (bool $cache) => $query->withCache($cache)->get()->pluck('_id')->all();
    $first = $read(true);
    $before = $hits;
    $second = $read(true);
    $direct = $read(false);
    verifyWrite($first === $expected && $second === $direct && $direct === $expected && $hits === $before + 1,
        'Cached and direct reads diverged: ' . json_encode(compact('expected', 'first', 'second', 'direct')));
    foreach ([true, true, false] as $cache) {
        $page = $query->withCache($cache)->paginate(10, 1);
        verifyWrite($page->total() === count($expected) && array_column($page->items(), '_id') === $expected,
            'Unexpected page or count.');
    }
};
$workers = [];
$created = [];
try {
    checkQueryConsistency($client, $cache, $prefix, $start, $join, $check, $hits);
    checkUnknownBulk($client, $prefix, $start, $join, $check);
    checkByQuerySwitch($client, $prefix, $start, static function () use (&$hits): int {
        return $hits;
    });
    checkMetadataSwitch($client, $cache, $prefix, $dir, $start, $join);
    checkDependencySwitch($client, $cache, $prefix, $dir, $start, $join);
    $api = $client->raw()->indices();
    $api->putIndexTemplate(['name' => $template, 'body' => [
        'index_patterns' => [$logs . '*'],
        'template' => ['settings' => $settings, 'aliases' => [$alias => new stdClass()]],
    ]]);
    try {
        $indices->create($logs . '1', ['settings' => $settings]);
        $created[] = $logs . '1';
        $docs->create($logs . '1', 1, ['rank' => 1]);
        $warm = (new QueryBuilder($client, $alias))->orderBy('rank')->cacheFullResult();
        $check($warm, ['1']);
        foreach (['template' => 2, 'unknown' => 3, 'implicit-single' => 4, 'implicit-bulk' => 5] as $mode => $id) {
            verifyWrite(!$indices->exists($logs . $id), "Unexpected {$mode} target before write.");
            // 新文档将出现在已缓存的全集末尾。先确认切片确实来自该全集。
            $tail = (clone $warm)->withCache()->skip($id - 1)->take(1);
            $before = $hits;
            verifyWrite($tail->get()->isEmpty() && $hits === $before + 1, "Missing warm {$mode} slice.");
            $created[] = $logs . $id;
            $join($start($mode));
            $expected = array_map('strval', range(1, $id));
            verifyWrite($tail->get()->pluck('_id')->all() === [(string) $id], "Stale {$mode} slice.");
            $check($warm, $expected);
            $check((new QueryBuilder($client, $alias))->orderBy('rank'), $expected);
            // 之后只改新物理索引，验证缓存依赖已更新，并非仅第一次回源碰巧正确。
            $docs->update($logs . $id, $id, ['rank' => 0]);
            $check($warm, [(string) $id, ...array_slice($expected, 0, -1)]);
            $docs->update($logs . $id, $id, ['rank' => $id]);
            $check($warm, $expected);
            echo "{$mode} rollover, existing and fresh readers, get and pagination OK\n";
        }
    } finally {
        $api->deleteIndexTemplate(['name' => $template]);
    }

    $indices->create($index, ['settings' => $settings]);
    $created[] = $index;
    $docs->create($index, 1, ['rank' => 1]);
    $warm = (new QueryBuilder($client, $index))->orderBy('rank');
    $check($warm, ['1']);
    foreach (['auto' => 2, 'outage' => 3] as $mode => $id) {
        $join($start($mode));
        if ($mode === 'outage') {
            $join($start('repair'));
        }
        $check($warm, array_map('strval', range(1, $id)));
        verifyWrite($docs->get($index, $id)['_version'] === 1, 'Repair repeated an ES write.');
        unlink($job);
    }
    echo "Default repository outage, automatic and separate-process repair without ES replay OK\n";
    $initial = (int) $cache->get($key);
    for ($i = 0; $i < 4; ++$i) {
        $workers[] = $start('invalidate');
    }
    foreach ($workers as $worker) {
        $join($worker);
    }
    verifyWrite((int) $cache->get($key) === $initial + 100, 'Lost concurrent invalidations.');
    echo "4 workers, 100 invalidations OK\n";
} finally {
    foreach ($workers as $worker) {
        if ($worker->isRunning()) {
            $worker->stop(1);
        }
    }
    try {
        foreach ($created as $name) {
            if ($indices->exists($name)) {
                $indices->delete($name);
            }
        }
    } finally {
        $files->deleteDirectory($dir);
        if (isset($redis)) {
            $connection = $redis->connection()->client();
            $cursor = null;
            do {
                $keys = $connection->scan($cursor, $prefix . ':*', 100);
                if ($keys) {
                    $connection->del($keys);
                }
            } while ($cursor !== 0);
        }
    }
}
