<?php

declare(strict_types=1);

use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/load-env.php';

const WORKERS = 8;
const INVALIDATIONS = 50;

function checkConcurrency(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// 只在隔离的测试服务上运行。子进程各自创建 Redis 和 ES 连接。
checkConcurrency(getenv('ES_INTEGRATION') === '1' && getenv('ES_PASSWORD') && getenv('ES_TEST_REDIS_HOST'),
    'Set ES_INTEGRATION=1, ES_PASSWORD and ES_TEST_REDIS_HOST.');
checkConcurrency(extension_loaded('redis'), 'Install ext-redis for the concurrency check.');
$worker = isset($argv[1]);
$index = $argv[1] ?? 'lowell_esqb_test_concurrency_' . bin2hex(random_bytes(8));
checkConcurrency((bool) preg_match('/^lowell_esqb_test_concurrency_[0-9a-f]{16}$/D', $index), 'Invalid test name.');
$prefix = $index . ':';
$key = 'es_index_cache_version:' . $index;
$app = new Container();
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Config());
$app->instance('request', Request::create('/products'));
$redis = new RedisManager($app, 'phpredis', ['default' => [
    'host' => getenv('ES_TEST_REDIS_HOST'), 'port' => (int) (getenv('ES_TEST_REDIS_PORT') ?: 6379),
]]);
Cache::swap(new Repository(new RedisStore($redis, $prefix)));
$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
]);

function barrier(string $stage): void
{
    Cache::increment($stage);
    $deadline = microtime(true) + 15;
    while ((int) Cache::get($stage) < WORKERS) {
        checkConcurrency(microtime(true) < $deadline, "Timeout at {$stage}.");
        usleep(5000);
    }
}

if ($worker) {
    $query = new class($client, $index, [
        'skip_bootstrap' => true, 'cache_enabled' => true, 'cache_retry_delay' => 30000, 'cache_retry_max' => 6,
    ]) extends QueryBuilder {
        // 所有 worker 使用相同投影。覆写处理器只为统计实际加载次数。
        protected function resultCacheScope(): ?string
        {
            return 'worker-v1';
        }

        protected function processResults(array $response)
        {
            Cache::increment('searches');
            usleep(120000); // 维持竞争窗口，确保其他进程有机会同时未命中。
            return parent::processResults($response);
        }
    };
    barrier('start');
    checkConcurrency($query->get()->pluck('num')->all() === [42], 'Invalid get result.');
    $version = (int) Cache::get($key);
    Cache::add('worker_version', $version, 90);
    checkConcurrency($version > 0 && (int) Cache::get('worker_version') === $version,
        'Concurrent cold reads did not converge on one version.');
    barrier('paginate');
    $page = $query->paginate(5, 1);
    checkConcurrency($page->total() === 1 && array_column($page->items(), 'num') === [42], 'Invalid page.');
    barrier('invalidate');
    for ($i = 0; $i < INVALIDATIONS; $i++) {
        QueryBuilder::clearIndexCache($index);
    }
    exit(0);
}

$indices = new IndexManager($client);
$workers = [];
$created = false;
try {
    $indices->create($index, ['settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0]]);
    $created = true;
    $docs = new DocumentManager($client, defaultRefresh: true);
    $docs->index($index, 1, ['num' => 42]);
    $initial = (int) Cache::get($key);
    checkConcurrency($initial > 0 && Cache::forget($key), 'Missing version.');
    $started = hrtime(true);
    for ($i = 0; $i < WORKERS; $i++) {
        $process = new Process([PHP_BINARY, __FILE__, $index]);
        $process->setTimeout(45)->start();
        $workers[] = $process;
    }
    foreach ($workers as $process) {
        checkConcurrency($process->wait() === 0, $process->getErrorOutput() . $process->getOutput());
    }
    $workersMs = (hrtime(true) - $started) / 1e6;
    $queries = (int) Cache::get('searches');
    $workerVersion = (int) Cache::get('worker_version');
    checkConcurrency($workerVersion > 0 && $workerVersion !== $initial, 'Reused an evicted version.');
    $increments = (int) Cache::get($key) - $workerVersion;
    checkConcurrency($queries === 2, "Expected one search per operation, got {$queries}.");
    checkConcurrency($increments === WORKERS * INVALIDATIONS, "Invalidation count {$increments}.");

    // 旧请求完成时锁已过期且被另一进程接管。旧请求不得删除新持有者的锁或覆盖其数据。
    $query = new class($client, $index, ['cache_enabled' => true, 'skip_bootstrap' => true]) extends QueryBuilder {
        public $successor;

        protected function resultCacheScope(): ?string
        {
            return 'takeover-v1';
        }

        protected function determineLockTTL()
        {
            return 1;
        }
        protected function processResults(array $response)
        {
            if ($this->successor !== null) {
                return parent::processResults($response);
            }
            usleep(1100000);
            $key = $this->generateCacheKey();
            $this->successor = Cache::lock('lock:' . $key, 10);
            checkConcurrency($this->successor->get(), 'Could not take over expired lock.');
            Cache::put($key, collect([['num' => 43]]), 10);
            return parent::processResults($response);
        }
    };
    checkConcurrency($query->get()->first()['num'] === 42, 'Original read lost.');
    checkConcurrency($query->successor->isOwnedByCurrentProcess(), 'Old owner released the new lock.');
    checkConcurrency($query->get()->first()['num'] === 43, 'Old owner overwrote the new cache.');
    $query->successor->release();
    $plain = new QueryBuilder($client, $index, ['cache_enabled' => true, 'skip_bootstrap' => true]);
    checkConcurrency($plain->get()->first()['num'] === 42, 'Unexpected result from a different output policy.');
    $reader = $query->newQuery();
    checkConcurrency($reader->get()->first()['num'] === 43, 'Missing shared result.');
    Cache::forget($key);
    checkConcurrency($reader->get()->first()['num'] === 42, 'Reused stale result after version eviction.');
    if (PHP_INT_SIZE >= 8) {
        Cache::forever($key, 9007199254740992);
        QueryBuilder::clearIndexCache($index);
        checkConcurrency((int) Cache::get($key) === 9007199254740993, 'Version lost precision.');
    }
    // 老版本在开启序列化时写入的整数不能直接用 Redis INCR，写后仍须轮换版本。
    $redis->connection()->setex($prefix . $key, 90, serialize(123));
    QueryBuilder::clearIndexCache($index);
    checkConcurrency((int) Cache::get($key) > 0 && (int) Cache::get($key) !== 123, 'Serialized version was not rotated.');
    printf("%d workers in %.1f ms, %d contended searches, %d invalidations, lock takeover and version eviction OK\n",
        WORKERS, $workersMs, $queries, $increments);
} finally {
    foreach ($workers as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
    try {
        if ($created) {
            $indices->delete($index);
        }
    } finally {
        // 只清理本次随机前缀，不刷新 Redis 数据库。
        $connection = $redis->connection()->client();
        $cursor = null;
        do {
            $keys = $connection->scan($cursor, $prefix . '*', 100);
            if ($keys) {
                $connection->del($keys);
            }
        } while ($cursor !== 0);
    }
}
