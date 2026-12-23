<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Redis\RedisManager;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

function verifyWrite(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// 旧进程始终保留自己的 Composer、客户端、构建器和进程内 Mapping。两个进程只共享外部存储。
$store = $argv[1] ?? '';
$legacy = ($argv[3] ?? null) === '--worker';
verifyWrite(in_array($store, ['redis', 'file'], true) && isset($argv[2]) && is_file($argv[2])
    && ($legacy ? $argc === 5 : $argc <= 4),
    'Usage: php scripts/check-rolling-cache.php redis|file stable/vendor/autoload.php [candidate/vendor/autoload.php]');
$prefix = $legacy ? $argv[4] : 'lowell_esqb_test_rolling_' . bin2hex(random_bytes(8));
verifyWrite((bool) preg_match('/^lowell_esqb_test_rolling_[0-9a-f]{16}$/D', $prefix), 'Invalid test prefix.');
$dir = sys_get_temp_dir() . '/' . $prefix;
verifyWrite(!$legacy || is_dir($dir), 'Missing test directory.');
require $legacy ? $argv[2] : ($argv[3] ?? dirname(__DIR__) . '/vendor/autoload.php');
require dirname(__DIR__) . '/tests/Laravel/releases.php';
require __DIR__ . '/query-consistency.php';

$package = 'lowell/laravel-es-query-builder';
$reference = InstalledVersions::getReference($package);
if ($legacy) {
    verifyWrite(ltrim(InstalledVersions::getPrettyVersion($package), 'v') === '2.1.0'
        && $reference === RELEASE_COMMITS['2.1.0'], 'Expected the published v2.1.0 baseline.');
} else {
    verifyWrite($reference !== RELEASE_COMMITS['2.1.0'], 'Candidate must differ from v2.1.0.');
    if (isset($argv[3])) {
        verifyWrite(InstalledVersions::getPrettyVersion($package) === CANDIDATE_VERSION,
            'Expected the installed candidate ZIP.');
    }
}
verifyWrite(getenv('ES_INTEGRATION') === '1' && getenv('ES_HOSTS') && getenv('ES_PASSWORD'),
    'Use a disposable test cluster with ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD.');
$files = new Filesystem();
if ($store === 'redis') {
    verifyWrite(extension_loaded('redis') && getenv('ES_TEST_REDIS_HOST'), 'Requires ext-redis and ES_TEST_REDIS_HOST.');
    $redis = new RedisManager(new Container(), 'phpredis', ['default' => [
        'host' => getenv('ES_TEST_REDIS_HOST'), 'port' => (int) (getenv('ES_TEST_REDIS_PORT') ?: 6379),
    ]]);
    $cache = new Repository(new RedisStore($redis, $prefix . ':'));
} else {
    $cache = new Repository(new FileStore($files, $dir . '/cache'));
}
$events = [];
$client = EsClientFactory::fromConfig([
    'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
    'observability' => ['observer' => static function (array $event) use (&$events): void {
        if (in_array($event['operation'], ['cache.get', 'cache.paginate'], true)) {
            $events[] = $event['operation'] . '.' . $event['outcome'];
        }
    }],
]);
$server = $client->info()['version']['number'];
verifyWrite((int) $server === EsClientFactory::sdkMajor($client)
    && (!getenv('ES_TEST_SERVER_VERSION') || getenv('ES_TEST_SERVER_VERSION') === $server),
    'Unexpected Elasticsearch or SDK version.');
ClientCache::register($client, $cache);
$docs = new DocumentManager($client, defaultRefresh: true);
$aliases = new AliasManager($client);
$first = $prefix . '_a';
$second = $prefix . '_b';
$alias = $prefix . '_read';

// 普通查询沿用旧键。分页从独立计数改成单请求精确总数，首次跨版本读取应重新填充各自的页。
$read = static function (array $ids, string $get, string $page) use ($client, $alias, &$events): void {
    static $query;
    $query ??= (new QueryBuilder($client, $alias))->orderBy('sku')->withCache();
    foreach ([[$get, $page], ['hit', 'hit']] as [$getOutcome, $pageOutcome]) {
        $events = [];
        verifyWrite($query->get()->pluck('_id')->all() === $ids, 'Stale alias results.');
        $result = $query->paginate(1, 2);
        verifyWrite($result->total() === count($ids) && array_column($result->items(), '_id') === [$ids[1]],
            'Stale second page or total.');
        verifyWrite($events === ["cache.get.{$getOutcome}", "cache.paginate.{$pageOutcome}"],
            'Unexpected rolling cache events: ' . json_encode($events));
    }
};

// 复用同一条 ES 请求。每个版本号只允许旧进程读取一种投影，避免旧版自身的投影碰撞。
$projections = static function (string $index, string $expected) use ($client, $legacy, &$events): void {
    foreach ([false, true] as $generation) {
        $explicit = $legacy ? $generation : !$generation;
        $query = scriptProjection($client, $index, $generation, $explicit);
        verifyWrite($query->toDslJson() === scriptProjection($client, $index, $generation, !$explicit)->toDslJson(),
            'Expected identical script requests.');
        $events = [];
        verifyProjection($query, $explicit);
        verifyProjection($query, $explicit);
        verifyWrite($events === ["cache.get.{$expected}", 'cache.get.hit'], 'Unexpected cross-version projection hit.');
    }
};

if ($legacy) {
    // 等待父进程逐步切换读写流量。每步完成后才允许另一端继续，无需依赖定时等待。
    while (($command = fgets(STDIN)) !== false) {
        switch (trim($command)) {
            case 'warm':
                $docs->create($first, 1, ['sku' => 1]);
                $docs->create($first, 2, ['sku' => 2]);
                $read(['1', '2'], 'miss', 'miss');
                $projections($first, 'miss');
                break;
            case 'project':
                $projections($first, 'hit');
                $projections($alias, 'miss');
                break;
            case 'update':
                $read(['3', '1', '2'], 'miss', 'miss');
                $docs->update($first, 1, ['sku' => 4]);
                break;
            case 'read-secondary':
                $read(['4', '5'], 'miss', 'miss');
                break;
            case 'switch-back':
                $aliases->switchTo($alias, $first);
                break;
            case 'rollback':
                $read(['3', '2', '1'], 'hit', 'miss');
                break;
            default:
                throw new RuntimeException('Unknown rolling command.');
        }
        echo $command;
    }
    exit(0);
}

$owner = bin2hex(random_bytes(16));
$indices = new IndexManager($client);
$input = new InputStream();
$worker = new Process([PHP_BINARY, __FILE__, $store, $argv[2], '--worker', $prefix]);
$worker->setInput($input)->setTimeout(120);
$old = static function (string $command) use ($input, $worker): void {
    $input->write($command . "\n");
    $ok = $worker->waitUntil(static fn (string $type, string $data) => $type === Process::OUT && trim($data) === $command);
    verifyWrite($ok, "v2.1.0 failed at {$command}: " . $worker->getErrorOutput());
};
verifyWrite(mkdir($dir, 0700), 'Expected a new test directory.');
try {
    foreach ([$first, $second] as $index) {
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['_meta' => ['owner' => $owner], 'properties' => ['sku' => ['type' => 'integer']]],
        ]);
    }
    $aliases->add($alias, $first);
    $docs->create($second, 4, ['sku' => 4]);
    $docs->create($second, 5, ['sku' => 5]);
    $worker->start();
    $old('warm');
    $read(['1', '2'], 'hit', 'miss');
    $projections($first, 'miss');
    $projections($alias, 'miss');
    $old('project');
    $projections($alias, 'hit');

    $docs->create($first, 3, ['sku' => 0]);
    $old('update');
    $read(['3', '2', '1'], 'miss', 'miss');
    $aliases->switchTo($alias, $second);
    $old('read-secondary');
    $read(['4', '5'], 'hit', 'miss');
    $old('switch-back');
    $read(['3', '2', '1'], 'miss', 'miss');
    $old('rollback');
    $input->close();
    verifyWrite($worker->wait() === 0, 'Old worker failed: ' . $worker->getErrorOutput());
} finally {
    if ($worker->isRunning()) {
        $worker->stop(1);
    }
    try {
        foreach ([$first, $second] as $index) {
            if ($indices->exists($index)) {
                verifyWrite(($indices->getMapping($index)[$index]['mappings']['_meta']['owner'] ?? null) === $owner,
                    'Rolling test index identity changed. Cleanup refused.');
                $indices->delete($index);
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
echo "Elasticsearch {$server}, {$store}, v2.1.0 and candidate: cross-process hits, writes, alias switches, pages and script projections OK\n";
