<?php

declare(strict_types=1);

use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Redis\RedisManager;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

if (getenv('ES_INTEGRATION') !== '1' || !getenv('ES_HOSTS') || !getenv('ES_PASSWORD')
    || !getenv('ES_TEST_REDIS_HOST') || !extension_loaded('redis')) {
    throw new RuntimeException('Use disposable services with ES_INTEGRATION=1, ES_HOSTS, ES_PASSWORD, ES_TEST_REDIS_HOST and ext-redis.');
}

function aliasSampleCount(string $value, int $max): int
{
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]])
        ?: throw new InvalidArgumentException("Expected an integer from 1 to {$max}.");
}

/** 仅让无关索引的一次失效和删除兜底失败。恢复仓库后先读热别名，再触发冷键补偿。 */
function markAliasVersionPending(Repository $cache, string $index): int
{
    $key = QueryCacheManager::indexKey($index);
    $version = QueryCacheManager::version($key, $cache);
    $store = $cache->getStore();
    $events = $cache->getEventDispatcher();
    if ($store instanceof RedisStore) {
        $store->setConnection('offline');
    } else {
        $offline = new Dispatcher();
        $offline->listen([RetrievingKey::class, ForgettingKey::class], static fn () => throw new RuntimeException('Offline.'));
        $cache->setEventDispatcher($offline);
    }
    try {
        if (QueryCacheManager::invalidate($index, $key, $cache)) {
            throw new RuntimeException('Expected a pending version invalidation.');
        }
    } finally {
        if ($store instanceof RedisStore) {
            $store->setConnection('default');
        } else {
            $cache->setEventDispatcher($events);
        }
    }
    return $version;
}

// 保留原生 Repository 和 Store 的类型和分支。仓库 many 只计一次，FileStore 仍逐键读取。
final class AliasReadMeter
{
    private bool $active = false;
    private array $counts = [];
    private array $commands = [];
    private array $requests = [];

    public function __construct(Dispatcher $events)
    {
        $events->listen(RetrievingKey::class, function (): void {
            if ($this->active) {
                ++$this->counts['get'];
                ++$this->counts['keys'];
            }
        });
        $events->listen(RetrievingManyKeys::class, function (RetrievingManyKeys $event): void {
            if ($this->active) {
                ++$this->counts['many'];
                $this->counts['keys'] += count($event->keys);
            }
        });
        $events->listen(CommandExecuted::class, function (CommandExecuted $event): void {
            if ($this->active) {
                $name = strtolower($event->command);
                $this->commands[$name] = ($this->commands[$name] ?? 0) + 1;
            }
        });
    }

    public function observe(array $event): void
    {
        if (!$this->active) {
            return;
        }
        $operation = $event['operation'];
        if ($event['type'] === 'request') {
            $this->requests[$operation] = ($this->requests[$operation] ?? 0) + 1;
        } elseif ($operation === 'cache.get') {
            $outcome = $event['outcome'];
            $this->counts[$outcome] = ($this->counts[$outcome] ?? 0) + 1;
        }
    }

    /** 准备动作、断言和后续验证不计时。所有样本均开启事件计数，读操作不重试。 */
    public function measure(string $phase, int $samples, callable $prepare, callable $read, string $expected): array
    {
        $this->counts = ['get' => 0, 'many' => 0, 'keys' => 0, 'hit' => 0, 'miss' => 0];
        $this->commands = $this->requests = $times = [];
        for ($i = 0; $i < $samples; ++$i) {
            [$rank, $revision] = $prepare($i);
            $this->active = true;
            $start = hrtime(true);
            $rows = $read();
            $times[] = hrtime(true) - $start;
            $this->active = false;
            $this->verify($rows, $rank, $revision, $phase);
            if ($expected === 'miss') {
                // 即使首次读取正确，也需确认回填值没有倒退。
                $this->verify($read(), $rank, $revision, $phase);
            }
        }
        $searches = $this->requests['search'] ?? 0;
        if ($this->counts['hit'] !== ($expected === 'hit' ? $samples : 0)
            || $this->counts['miss'] !== ($expected === 'miss' ? $samples : 0)
            || $searches !== ($expected === 'hit' ? 0 : $samples)
            || isset($this->counts['error']) || isset($this->counts['fallback'])) {
            throw new RuntimeException("Unexpected hit, miss or ES request count in {$phase}.");
        }
        sort($times, SORT_NUMERIC);
        $ms = static fn (float $p) => round($times[(int) ceil($samples * $p) - 1] / 1e6, 4);
        return [
            'samples' => $samples, 'p50_ms' => $ms(0.50), 'p95_ms' => $ms(0.95),
            'repository_get_per_read' => $this->counts['get'] / $samples,
            'repository_many_per_read' => $this->counts['many'] / $samples,
            'repository_keys_per_read' => $this->counts['keys'] / $samples,
            'redis_commands_per_read' => array_sum($this->commands) / $samples,
            'redis_commands' => $this->commands, 'es_requests' => $this->requests, 'searches' => $searches,
            'hits' => $this->counts['hit'], 'hit_rate' => $this->counts['hit'] / $samples, 'stale' => 0,
        ];
    }

    private function verify(array $rows, int $rank, int $revision, string $phase): void
    {
        if (count($rows) !== 1 || ($rows[0]['_id'] ?? null) !== (string) $rank
            || ($rows[0]['n'] ?? null) !== $rank || ($rows[0]['revision'] ?? null) !== $revision
            || ($rows[0]['tenant'] ?? null) !== 'A') {
            throw new RuntimeException("Missing or stale result in {$phase}.");
        }
    }
}

$sizes = array_unique(array_map(static fn (string $n) => aliasSampleCount($n, 100),
    explode(',', getenv('ES_ALIAS_SIZES') ?: '1,4,12,50,100')));
sort($sizes);
$samples = aliasSampleCount(getenv('ES_ALIAS_SAMPLES') ?: '21', 1000);
$mutations = aliasSampleCount(getenv('ES_ALIAS_MUTATIONS') ?: '3', 100);
$config = [
    'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
    'username' => getenv('ES_USERNAME') ?: 'elastic', 'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
];
$client = EsClientFactory::fromConfig($config);
$server = $client->info()['version']['number'];
if ((int) $server !== EsClientFactory::sdkMajor($client)
    || (getenv('ES_TEST_SERVER_VERSION') && getenv('ES_TEST_SERVER_VERSION') !== $server)) {
    throw new RuntimeException('Unexpected Elasticsearch or SDK version.');
}
$app = new Container();
$events = new Dispatcher($app);
$meter = new AliasReadMeter($events);
Telemetry::register($client, ['observer' => $meter->observe(...)]);
$redis = new RedisManager($app, 'phpredis', ['default' => [
    'host' => getenv('ES_TEST_REDIS_HOST'), 'port' => (int) (getenv('ES_TEST_REDIS_PORT') ?: 6379),
]]);
$redis->connection()->setEventDispatcher($events);
$connection = $redis->connection()->client();
$prefix = 'lowell_esqb_test_alias_' . bin2hex(random_bytes(8));
$owner = bin2hex(random_bytes(16));
$dir = sys_get_temp_dir() . '/' . $prefix;
$files = new Filesystem();
$stores = ['redis' => new RedisStore($redis, $prefix . ':'), 'file' => new FileStore($files, $dir)];
// 建表和清理使用独立客户端，不因切换测试仓库而产生额外版本键。
$indices = new IndexManager(EsClientFactory::fromConfig($config));
$aliases = new AliasManager($client);
$docs = new DocumentManager($client, defaultRefresh: true);
$report = [
    'server' => $server, 'sdk' => EsClientFactory::sdkVersion($client), 'php' => PHP_VERSION,
    'laravel' => Composer\InstalledVersions::getPrettyVersion('laravel/framework'),
    'sizes' => $sizes, 'hit_samples' => $samples, 'mutation_samples' => $mutations,
];
$physical = [];
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Expected a new FileStore directory.');
}
try {
    // 共用一组物理索引，每个别名包含前 N 个。0 号是替换 1 号的备用索引。
    $body = [];
    for ($n = 0; $n <= max($sizes); ++$n) {
        $bindings = [];
        foreach ($sizes as $size) {
            if ($n > 0 && $n <= $size) {
                foreach (array_keys($stores) as $name) {
                    $bindings["{$prefix}_{$name}_{$size}"] = [];
                }
            }
        }
        $physical[$n] = $prefix . '_p' . $n;
        $indices->create($physical[$n], [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['_meta' => ['owner' => $owner], 'properties' => [
                'tenant' => ['type' => 'keyword'], 'n' => ['type' => 'integer'], 'revision' => ['type' => 'integer'],
            ]],
            'aliases' => $bindings,
        ]);
        $body[] = ['create' => ['_index' => $physical[$n], '_id' => (string) $n]];
        $body[] = ['n' => $n, 'tenant' => 'A', 'revision' => 0];
    }
    $seed = $client->bulk(['body' => $body, 'refresh' => true]);
    if ($seed['errors'] || count($seed['items']) !== count($physical)) {
        throw new RuntimeException('Failed to seed alias fixtures.');
    }

    foreach ($stores as $name => $store) {
        $cache = new Repository($store);
        $cache->setEventDispatcher($events);
        ClientCache::register($client, $cache);
        foreach ($sizes as $size) {
            $alias = "{$prefix}_{$name}_{$size}";
            $docs->index($physical[1], 1, ['tenant' => 'A', 'n' => 1, 'revision' => 0]);
            $make = static fn (bool $cache = true) => (new QueryBuilder($client, $alias, [
                'cache_enabled' => $cache, 'cache_strategy' => 'long', 'throw_exceptions' => true,
            ]))->where('tenant', 'A')->orderBy('n')->take(1);
            $query = $make();
            $reuse = static fn () => $query->get()->all();
            $original = static fn () => [1, 0];
            $read = static fn () => $make()->get()->all();
            $reuse();
            $read();
            $run = [];
            $run['reuse'] = $meter->measure('reuse', $samples, $original, $reuse, 'hit');
            $run['fresh'] = $meter->measure('fresh', $samples, $original, $read, 'hit');
            $unrelated = $prefix . '_unrelated';
            $key = QueryCacheManager::indexKey($unrelated);
            $version = markAliasVersionPending($cache, $unrelated);
            $run['pending'] = $meter->measure('pending', $samples, $original, $reuse, 'hit');
            if ((int) $cache->get($key) !== $version || QueryCacheManager::version($key, $cache) !== $version + 1) {
                throw new RuntimeException('Expected a single repair on the next read of the affected key.');
            }
            if (!$run['reuse']['repository_keys_per_read']
                || ($name === 'redis' && !$run['reuse']['redis_commands_per_read'])) {
                throw new RuntimeException('Cache or Redis event counters unavailable.');
            }
            // 比较旧版本时保留原始数据。CI 独立校验命令数，避免将宿主机耗时当作通过条件。
            if (getenv('ES_ALIAS_ASSERT_BATCH') === '1') {
                foreach (['reuse' => 4, 'fresh' => 6, 'pending' => 4] as $case => $limit) {
                    $metrics = $run[$case];
                    if ($metrics['repository_keys_per_read'] < $size
                        || $metrics['repository_get_per_read'] + $metrics['repository_many_per_read'] > $limit
                        || ($name === 'redis' && ($metrics['redis_commands_per_read'] > $limit
                            || ($metrics['redis_commands']['mget'] ?? 0) < $samples))) {
                        throw new RuntimeException("Unexpected {$name} read count for {$case} ({$size} sources).");
                    }
                }
            }
            $run['disabled'] = $meter->measure('disabled', $mutations, $original,
                static fn () => $make(false)->get()->all(), 'disabled');
            $cold = clone $query;
            $run['cold'] = $meter->measure('cold', $mutations, static function (int $i) use ($cold): array {
                $cold->setVersion('cold-' . $i);
                return [1, 0];
            }, static fn () => $cold->get()->all(), 'miss');

            $run['evicted'] = $meter->measure('evicted', $mutations, static function (int $i) use ($client, $physical, $cache): array {
                // 绕开管理器模拟外部变更，只淘汰来源的版本键，故意留下旧的缓存正文。
                $client->update(['index' => $physical[1], 'id' => '1', 'body' => ['doc' => ['revision' => $i + 1]], 'refresh' => true]);
                if (!$cache->forget(QueryCacheManager::indexKey($physical[1]))) {
                    throw new RuntimeException('Expected a cached physical index version.');
                }
                return [1, $i + 1];
            }, $reuse, 'miss');
            $run['after_write'] = $meter->measure('after_write', $mutations, static function (int $i) use ($docs, $physical): array {
                $docs->update($physical[1], 1, ['revision' => -1 - $i]);
                return [1, -1 - $i];
            }, $reuse, 'miss');
            $run['switch'] = $meter->measure('switch', $mutations, static function (int $i) use ($aliases, $alias, $physical, $mutations): array {
                $next = $i % 2;
                $aliases->update([
                    ['remove' => ['alias' => $alias, 'index' => $physical[1 - $next]]],
                    ['add' => ['alias' => $alias, 'index' => $physical[$next]]],
                ]);
                return $next === 0 ? [0, 0] : [1, -$mutations];
            }, $reuse, 'miss');
            $report['stores'][$name][$size] = $run;
        }
    }
} finally {
    try {
        foreach ($physical as $index) {
            if ($indices->exists($index)) {
                if (($indices->getMapping($index)[$index]['mappings']['_meta']['owner'] ?? null) !== $owner) {
                    throw new RuntimeException('Benchmark index identity changed. Cleanup refused.');
                }
                $indices->delete($index);
            }
        }
    } finally {
        $files->deleteDirectory($dir);
        $cursor = null;
        do {
            $keys = $connection->scan($cursor, $prefix . ':*', 100);
            if ($keys) {
                $connection->del($keys);
            }
        } while ($cursor !== 0);
    }
}
echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
