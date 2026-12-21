<?php

declare(strict_types=1);

use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Orchestra\Testbench\Foundation\Application;
use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';

// 只接入显式指定的隔离服务。父进程负责投递和切换别名，子进程运行一次 Laravel Redis worker。
if (getenv('ES_INTEGRATION') !== '1' || !getenv('ES_HOSTS') || !getenv('ES_PASSWORD')
    || !getenv('ES_TEST_REDIS_HOST') || !extension_loaded('redis') || !class_exists(Application::class)) {
    throw new RuntimeException('Require dev dependencies, ext-redis, ES_INTEGRATION=1, ES_HOSTS, ES_PASSWORD and ES_TEST_REDIS_HOST.');
}

const BATCH_SIZE = 100;

final class WorkerProgress
{
    public int $processed = 0;

    public function __construct(public readonly EsClientInterface $client)
    {
    }
}

final class CatalogRead implements ShouldQueue
{
    public function __construct(private readonly int $sequence)
    {
    }

    public function handle(WorkerProgress $progress, EsClientInterface $client): void
    {
        if ($client !== $progress->client || $this->sequence !== $progress->processed) {
            throw new RuntimeException("Client changed or out-of-order job at {$this->sequence}.");
        }
        // 第一批交替，第二批按 9:1 倾斜。每批的两个租户都必须先冷读再命中。
        $generation = intdiv($this->sequence, BATCH_SIZE) + 1;
        $tenant = $this->sequence % ($generation === 1 ? 2 : 10) === 1 ? 'beta' : 'alpha';
        config(['elasticsearch.query_builder.cache_scope' => $tenant]);
        try {
            // 由真实 worker 重置 scoped 绑定。上一个任务的过滤条件不能影响本次公共查询。
            $query = app('probe.catalog');
            if (!$query->getHealth() || $query->get(['rank'])->count() !== 4) {
                throw new RuntimeException("Unexpected public query at {$this->sequence}.");
            }
            // 隔离缓存不能代替授权过滤。切换后只有使用新的 text 映射才能匹配 Blue Sky。
            $rows = $query->where('tenant', 'term', $tenant, 'filter')->where('title', 'Blue')
                ->orderBy('rank')->get();
            if ($rows->pluck('_id')->all() !== ["{$generation}-{$tenant}-1", "{$generation}-{$tenant}-2"]
                || $rows->pluck('tenant')->all() !== [$tenant, $tenant]) {
                throw new RuntimeException("Wrong IDs, scope or mapping at {$this->sequence}.");
            }
            ++$progress->processed;
        } finally {
            config(['elasticsearch.query_builder.cache_scope' => '']);
        }
    }
}

$alias = $argv[1] ?? 'lowell_esqb_test_queue_' . bin2hex(random_bytes(8));
if (!preg_match('/^lowell_esqb_test_queue_[0-9a-f]{16}$/D', $alias)) {
    throw new InvalidArgumentException('Invalid test queue.');
}
// Testbench 默认异常处理器只输出错误，CLI 仍可能以状态 0 结束。两个进程均须严格失败。
$abort = static function (Throwable $error): never {
    do {
        fprintf(STDERR, "%s in %s:%d: %s\n", $error::class, basename($error->getFile()), $error->getLine(), $error->getMessage());
    } while ($error = $error->getPrevious());
    exit(1);
};
try {
    $app = Application::create();
} catch (Throwable $error) {
    $abort($error);
}
set_exception_handler($abort);
$app['config']->set('database.redis', [
    'client' => 'phpredis',
    'default' => ['host' => getenv('ES_TEST_REDIS_HOST'), 'port' => (int) (getenv('ES_TEST_REDIS_PORT') ?: 6379)],
]);
$app['config']->set('queue.connections.probe', ['driver' => 'redis', 'connection' => 'default', 'queue' => $alias]);
$events = [];
$prefix = $alias . ':';
$app['config']->set('elasticsearch', [
    'default_index' => $alias, 'prefix' => '',
    'client' => [
        'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
        'username' => getenv('ES_USERNAME') ?: 'elastic',
        'password' => getenv('ES_PASSWORD'),
        'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
        'cache_repository' => new Repository(new RedisStore($app['redis'], $prefix, 'default', false)),
        'observability' => ['observer' => static function (array $event) use (&$events): void {
            $key = $event['operation'] . '.' . $event['outcome'];
            $events[$key] = ($events[$key] ?? 0) + 1;
        }],
    ],
    'query_builder' => ['cache_enabled' => true, 'cache_strategy' => 'long', 'server_info_ttl' => 120],
]);
$app->register(EsQueryBuilderServiceProvider::class);
$client = $app->make(EsClientInterface::class);
$queue = $app['queue']->connection('probe');

if (isset($argv[1])) {
    $app->scoped('probe.catalog', static fn ($app) => $app->make(QueryBuilder::class));
    $progress = new WorkerProgress($client);
    $app->instance(WorkerProgress::class, $progress);
    $worker = $app['queue.worker'];
    $failure = null;
    $app['events']->listen(JobFailed::class, static function (JobFailed $event) use ($worker, &$failure): void {
        $failure = $event->exception;
        $worker->shouldQuit = true;
    });
    $jobs = 2 * BATCH_SIZE;
    $status = $worker->daemon('probe', $alias, new WorkerOptions(sleep: 1, maxTries: 1, maxJobs: $jobs, maxTime: 60));
    if ($failure || $status !== 0 || $progress->processed !== $jobs || $queue->size() !== 0) {
        throw new RuntimeException("Worker stopped after {$progress->processed} successful jobs.", 0, $failure);
    }
    // 每个租户一次 info，每个租户每代一次映射、两次搜索（公共、授权）。
    $expected = ['info.success' => 2, 'getMapping.success' => 4, 'search.success' => 8,
        'cache.get.miss' => 8, 'cache.get.hit' => 2 * $jobs - 8];
    foreach ($expected as $event => $count) {
        if (($events[$event] ?? 0) !== $count) {
            throw new RuntimeException("Expected {$count} {$event}, observed " . json_encode($events));
        }
    }
    echo json_encode(['worker_pid' => getmypid(), 'jobs' => $progress->processed, 'events' => $events], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}

$server = $client->info()['version']['number'] ?? '';
if ((int) $server !== EsClientFactory::sdkMajor($client)
    || (getenv('ES_TEST_SERVER_VERSION') && getenv('ES_TEST_SERVER_VERSION') !== $server)) {
    throw new RuntimeException('Unexpected Elasticsearch or SDK version.');
}
$indices = $app->make(IndexManager::class);
$aliases = $app->make(AliasManager::class);
$created = [];
$process = new Process([PHP_BINARY, __FILE__, $alias]);
$process->setTimeout(75);
try {
    foreach ([1 => 'keyword', 2 => 'text'] as $generation => $type) {
        $index = $alias . '_' . $generation;
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'tenant' => ['type' => 'keyword'], 'title' => ['type' => $type], 'rank' => ['type' => 'integer'],
            ]],
        ]);
        $created[$generation] = $index;
        $rows = [];
        foreach (['alpha', 'beta'] as $tenant) {
            foreach ([1, 2] as $rank) {
                $rows[] = ['id' => "{$generation}-{$tenant}-{$rank}", 'document' => [
                    'tenant' => $tenant, 'rank' => $rank, 'title' => $generation === 1 ? 'Blue' : 'Blue Sky',
                ]];
            }
        }
        if ($app->make(BulkManager::class)->indexMany($index, $rows, ['refresh' => true])['succeeded'] !== 4) {
            throw new RuntimeException('Incomplete worker fixture.');
        }
    }
    $aliases->add($alias, $created[1]);
    for ($i = 0; $i < BATCH_SIZE; ++$i) {
        $queue->push(new CatalogRead($i));
    }
    $process->start();
    // RedisQueue::size 同时统计待取、保留和延时任务，第一批确认完成后才切换别名。
    while ($queue->size() > 0) {
        $process->checkTimeout();
        if (!$process->isRunning()) {
            throw new RuntimeException('Worker exited during warmup. ' . $process->getErrorOutput() . $process->getOutput());
        }
        usleep(20000);
    }
    $aliases->switchTo($alias, $created[2]);
    for ($i = BATCH_SIZE; $i < 2 * BATCH_SIZE; ++$i) {
        $queue->push(new CatalogRead($i));
    }
    $status = $process->wait();
    $report = json_decode($process->getOutput(), true);
    if ($status !== 0 || !is_array($report) || ($report['jobs'] ?? null) !== 2 * BATCH_SIZE || !isset($report['worker_pid'])) {
        throw new RuntimeException("Invalid worker report (exit {$status}). stderr: " . $process->getErrorOutput()
            . ' stdout: ' . $process->getOutput());
    }
    echo json_encode(['server' => $server, 'producer_pid' => getmypid(), 'alias_switches' => 1] + $report, JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    if ($process->isRunning()) {
        $process->stop(1);
    }
    try {
        foreach (array_reverse($created) as $index) {
            $indices->delete($index);
        }
    } finally {
        $queue->clear($alias);
        $redis = $app['redis']->connection()->client();
        $cursor = null;
        do {
            $keys = $redis->scan($cursor, $prefix . '*', 100);
            if ($keys) {
                $redis->del($keys);
            }
        } while ($cursor !== 0);
    }
}
