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
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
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
// 模拟禁止反序列化对象的宿主。旧版 Illuminate 会忽略额外的构造参数。
Cache::swap(new Repository(new RedisStore($redis, $prefix, 'default', false)));
$hits = 0;
$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'observability' => ['observer' => static function (array $event) use (&$hits): void {
        if ($event['outcome'] === 'hit' && in_array($event['operation'], ['cache.get', 'cache.paginate'], true)) {
            ++$hits;
        }
    }],
]);
$indices = new IndexManager($client);
$docs = new DocumentManager($client, defaultRefresh: true);
$settings = ['number_of_shards' => 1, 'number_of_replicas' => 0];
$alias = $index . '_read';
$daily = $index . '_daily_';
$oldIndex = $daily . '1';
$newIndex = $daily . '2';

// 写进程与读进程只共享 Redis 和 ES。禁止通过本进程内的静态 mapping 失效掩盖跨进程问题。
if (isset($argv[2])) {
    $docs = new DocumentManager($client, visibility: 'searchable');
    switch ($argv[2]) {
        case 'first-mapping-change':
            $indices->putMapping($index, ['properties' => [
                'caption' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]],
            ]]);
            $docs->update($index, 1, ['caption' => 'Red Fox']);
            break;
        case 'rollover':
            $indices->create($newIndex, [
                'settings' => $settings,
                'mappings' => ['properties' => ['title' => ['type' => 'text']]],
            ]);
            $docs->index($newIndex, 1, ['num' => 888, 'title' => 'Blue Sky']);
            break;
        case 'switch-alias':
            (new AliasManager($client))->switchTo($alias, $newIndex);
            break;
        case 'update-physical':
            $docs->update($newIndex, 1, ['num' => 999]);
            break;
        case 'update-lookup':
            $docs->update($index, 1, ['allowed' => [1000, 1001]]);
            break;
        case 'failed-invalidation':
            // 仅模拟本写进程的缓存连接故障。其他读写进程继续使用真实 Redis。
            $offline = new class($redis, $prefix) extends RedisStore {
                public function connection()
                {
                    throw new RuntimeException('Test cache outage.');
                }
            };
            ClientCache::register($client, new Repository($offline));
            $jobs = [];
            ClientCache::onInvalidationFailure($client, static function (string $name) use (&$jobs): void {
                $jobs[] = $name;
            });
            $response = $docs->update($index, 1, ['allowed' => [999]]);
            checkConcurrency($response['result'] === 'updated' && $jobs === [$index], 'Missing repair job.');
            checkConcurrency(!QueryBuilder::retryCacheInvalidation($client, $index) && $jobs === [$index],
                'Failed repair was acknowledged or enqueued again.');
            break;
        case 'repair':
            checkConcurrency(QueryBuilder::retryCacheInvalidation($client, $index), 'Redis repair failed.');
            break;
        default:
            throw new InvalidArgumentException('Unknown dependency check.');
    }
    exit(0);
}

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

$workers = [];
$created = [];
try {
    $indices->create($index, ['settings' => $settings]);
    $created[] = $index;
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
            Cache::put($key, ['items' => [['num' => 43]]], 10);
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

    $write = static function (string $operation) use ($index): void {
        (new Process([PHP_BINARY, __FILE__, $index, $operation]))->setTimeout(45)->mustRun();
    };
    $cached = static fn (string $target) => (new QueryBuilder($client, $target, ['cache_enabled' => true]))->orderBy('num');
    $read = static function (QueryBuilder $query, array $expected, string $stage, bool $warm = false) use (&$hits): void {
        $before = $hits;
        checkConcurrency($query->get()->pluck('num')->all() === $expected, "Invalid get at {$stage}.");
        $page = $query->paginate(5, 1);
        checkConcurrency($page->total() === count($expected) && array_column($page->items(), 'num') === $expected,
            "Invalid page at {$stage}.");
        checkConcurrency(!$warm || $hits - $before === 2, "Missing Redis hits at {$stage}.");
    };

    // 模拟已有的物理索引，首次读取时 Redis 尚无映射代次，结果缓存默认关闭。
    $mappingKey = QueryCacheManager::mappingKey($index);
    Cache::forget($mappingKey);
    $resultVersion = Cache::get($key);
    $existing = new QueryBuilder($client, $index);
    $initial = Cache::get($mappingKey);
    checkConcurrency((int) $initial > 0 && Cache::get($key) === $resultVersion,
        'An uncached read must establish the mapping version without changing the result version.');
    $write('first-mapping-change');
    checkConcurrency((int) Cache::get($mappingKey) === (int) $initial + 1, 'Mapping update did not rotate the generation.');
    $checkMapping = static function (QueryBuilder $reader): void {
        $reader->where('num', 'term', 42)->where('caption', 'like', '%Red Fox%');
        checkConcurrency(str_contains($reader->toDslJson(), '"caption.keyword"')
            && $reader->count() === 1 && $reader->get()->pluck('_id')->all() === ['1'],
            'Stale physical mapping after the first cross-process update.');
    };
    $checkMapping($existing->newQuery());
    $checkMapping(new QueryBuilder($client, $index));
    echo "First shared mapping generation on physical index without result caching OK\n";

    $indices->create($oldIndex, [
        'settings' => $settings,
        'mappings' => ['properties' => ['title' => ['type' => 'keyword']]],
        'aliases' => [$alias => []],
    ]);
    $created[] = $oldIndex;
    $docs->index($oldIndex, 1, ['num' => 100, 'title' => 'Blue']);
    $byAlias = $cached($alias);
    $wildcard = $cached($daily . '*');
    $read($byAlias, [100], 'original alias');
    $read($cached($alias), [100], 'warm alias', true);
    $read($wildcard, [100], 'original wildcard');

    // 子进程可能创建索引后异常退出，父进程也要负责清理。
    checkConcurrency(!$indices->exists($newIndex), 'Unexpected rollover target.');
    $created[] = $newIndex;
    $write('rollover');
    // 切别名前检查，避免切换顺带失效旧物理索引，掩盖单纯新增索引时的过期结果。
    $read($wildcard, [100, 888], 'expanded wildcard');
    $write('switch-alias');
    // 已存在的构建器在追加条件时必须使用新映射，旧 keyword 的 term 无法匹配 Blue Sky。
    $read((clone $byAlias)->where('title', 'Blue'), [888], 'reused alias mapping');
    $read($byAlias, [888], 'switched alias');
    $read($cached($alias), [888], 'new alias reader', true);

    $write('update-physical');
    $read($byAlias, [999], 'updated physical index');
    $read($cached($alias), [999], 'new physical reader', true);

    // 主索引不再变化，只更新独立的 terms lookup 文档，结果及分页总数均须失效。
    $docs->index($newIndex, 2, ['num' => 1000]);
    $docs->index($newIndex, 3, ['num' => 1001]);
    $docs->update($index, 1, ['allowed' => [999]]);
    $lookup = static fn () => $cached($newIndex)->whereIn('num', ['index' => $index, 'id' => '1', 'path' => 'allowed']);
    $authorized = $lookup();
    $read($authorized, [999], 'original lookup');
    $read($lookup(), [999], 'warm lookup', true);
    $write('update-lookup');
    $read($authorized, [1000, 1001], 'updated lookup');
    $read($lookup(), [1000, 1001], 'new lookup reader', true);
    $write('failed-invalidation');
    $write('repair');
    $read($authorized, [999], 'repaired lookup');
    $read($lookup(), [999], 'warm repaired lookup', true);
    echo "Writer cache outage and separate Redis repair process OK\n";
    echo "Cross-process alias mapping, searchable physical writes, wildcard rollover and terms lookup OK\n";
} finally {
    foreach ($workers as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
    try {
        foreach (array_reverse($created) as $target) {
            if ($indices->exists($target)) {
                $indices->delete($target);
            }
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
