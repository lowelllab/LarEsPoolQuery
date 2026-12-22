<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Redis\RedisManager;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/nested-scale-query.php';

if (getenv('ES_INTEGRATION') !== '1' || !getenv('ES_HOSTS') || !getenv('ES_PASSWORD')
    || !getenv('ES_TEST_REDIS_HOST') || !extension_loaded('redis')) {
    throw new RuntimeException('Use disposable services with ES_INTEGRATION=1, ES_HOSTS, ES_PASSWORD, ES_TEST_REDIS_HOST and ext-redis.');
}
$client = EsClientFactory::fromConfig([
    'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
]);
$server = $client->info()['version']['number'] ?? '';
if ((int) $server !== EsClientFactory::sdkMajor($client)
    || (getenv('ES_TEST_SERVER_VERSION') && getenv('ES_TEST_SERVER_VERSION') !== $server)) {
    throw new RuntimeException('Unexpected Elasticsearch or SDK version.');
}

const BASELINE_SAMPLES = 21;
const BASELINE_FIELDS = 40;

function baselineDocument(int $rank): array
{
    $document = ['rank' => $rank];
    for ($column = 1; $column < BASELINE_FIELDS; ++$column) {
        $document["f{$column}"] = $rank * BASELINE_FIELDS + $column;
    }
    return $document;
}

// 预热一次，逐次对账。计时不含断言和分位数计算，不对共享机器的绝对耗时设阈值。
function baselineTimes(callable $run, mixed $expected): array
{
    $times = [];
    for ($i = -1; $i < BASELINE_SAMPLES; ++$i) {
        $start = hrtime(true);
        $result = $run();
        $elapsed = hrtime(true) - $start;
        if ($result !== $expected) {
            throw new RuntimeException('Benchmark result changed between samples.');
        }
        if ($i >= 0) {
            $times[] = $elapsed;
        }
        unset($result);
    }
    sort($times, SORT_NUMERIC);
    $ms = static fn (float $p) => round($times[(int) ceil(BASELINE_SAMPLES * $p) - 1] / 1e6, 4);
    return ['p50_ms' => $ms(0.50), 'p95_ms' => $ms(0.95)];
}

$index = 'lowell_esqb_test_baseline_' . bin2hex(random_bytes(8));
$report = [
    'server' => $server, 'sdk' => EsClientFactory::sdkVersion($client), 'php' => PHP_VERSION,
    'samples' => BASELINE_SAMPLES, 'warmup' => 1, 'source_fields' => BASELINE_FIELDS,
];
foreach ([10, 100, 500, 1000] as $n) {
    $values = range(1, $n);
    foreach (['expanded', 'merged', 'explicit'] as $mode) {
        $query = nestedScaleQuery($client, $index, $values, $mode);
        $shape = nestedScaleShape($query, $mode, $n, $report['dsl'][$n]['expanded']['bytes'] ?? null);
        $json = $query->toDslJson();
        if (strlen($json) !== $shape['bytes']) {
            throw new RuntimeException('DSL byte count mismatch.');
        }
        $report['dsl'][$n][$mode] = $shape + baselineTimes(
            static fn () => nestedScaleQuery($client, $index, $values, $mode)->toDslJson(), $json,
        );
    }
}

$redis = new RedisManager(new Container(), 'phpredis', ['default' => [
    'host' => getenv('ES_TEST_REDIS_HOST'), 'port' => (int) (getenv('ES_TEST_REDIS_PORT') ?: 6379),
]]);
$connection = $redis->connection()->client();
$prefix = $index . ':';
$owner = bin2hex(random_bytes(16));
$indices = new IndexManager($client);
$events = [];
$searches = 0;
$observer = static function (array $event) use (&$events, &$searches): void {
    if ($event['operation'] === 'cache.get') {
        $events[] = $event;
    } elseif ($event['operation'] === 'search') {
        ++$searches;
    }
};
// 计时关闭观测，另用专用单分片索引的查询计数确认整个命中阶段没有额外搜索。
$queryCount = static function () use ($client, $index): int {
    $stats = $client->raw()->indices()->stats(['index' => $index, 'metric' => 'search']);
    $stats = is_array($stats) ? $stats : $stats->asArray();
    return $stats['indices'][$index]['total']['search']['query_total'];
};
try {
    $indices->create($index, [
        'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
        'mappings' => ['_meta' => ['owner' => $owner], 'dynamic' => false, 'properties' => ['rank' => ['type' => 'integer']]],
    ]);
    $documents = (static function (): Generator {
        for ($rank = 1; $rank <= 1000; ++$rank) {
            yield ['id' => "doc-{$rank}", 'document' => baselineDocument($rank)];
        }
    })();
    $bulk = (new BulkManager($client))->createMany($index, $documents, ['refresh' => true]);
    if ($bulk['errors'] || $bulk['succeeded'] !== 1000) {
        throw new RuntimeException('Cache fixtures incomplete.');
    }
    foreach (['array' => new ArrayStore(), 'redis' => new RedisStore($redis, $prefix, 'default', false)] as $name => $store) {
        ClientCache::register($client, new Repository($store));
        $options = ['skip_bootstrap' => true, 'cache_enabled' => true, 'cache_strategy' => 'long'];
        foreach ([10, 100, 1000] as $n) {
            $events = [];
            $searches = 0;
            Telemetry::register($client, ['observer' => $observer]);
            $query = (new QueryBuilder($client, $index, $options))->orderBy('rank')->take($n);
            $read = static fn () => $query->get()->all();
            $rows = $read();
            foreach ($rows as $i => $row) {
                $rank = $i + 1;
                if (($row['_id'] ?? null) !== "doc-{$rank}" || array_diff_assoc(baselineDocument($rank), $row)) {
                    throw new RuntimeException("Incorrect {$name} fixture at row {$rank}.");
                }
            }
            $bytes = strlen(serialize(['items' => $rows]));
            if (count($rows) !== $n || $read() !== $rows || $searches !== 1
                || array_column($events, 'outcome') !== ['miss', 'hit']
                || ($events[1]['payload_rows'] ?? null) !== $n || ($events[1]['payload_bytes'] ?? null) !== $bytes
                || !is_numeric($events[1]['read_ms'] ?? null) || $events[1]['read_ms'] < 0) {
                throw new RuntimeException("Invalid {$name} hit or metrics for {$n} rows.");
            }
            Telemetry::register($client, []);
            $before = $queryCount();
            $times = baselineTimes($read, $rows);
            $extra = $queryCount() - $before;
            if ($extra !== 0) {
                throw new RuntimeException("Cache hit benchmark triggered {$extra} extra ES searches.");
            }
            $report['cache'][$name][$n] = [
                'payload_rows' => $n, 'payload_bytes' => $bytes, 'extra_searches' => $extra,
            ] + $times;
        }
        // 两个独立作用域分别只差一行和一个字节，连续两次读取均应回源并报告超限。
        Telemetry::register($client, ['observer' => $observer]);
        $ten = array_slice($rows, 0, 10);
        $bytes = $report['cache'][$name][10]['payload_bytes'];
        foreach (['max_rows' => 9, 'max_bytes' => $bytes - 1] as $reason => $limit) {
            $events = [];
            $searches = 0;
            $query = (new QueryBuilder($client, $index, $options + [
                'cache_scope' => $reason, 'cache_' . $reason => $limit,
            ]))->orderBy('rank')->take(10);
            if ($query->get()->all() !== $ten || $query->get()->all() !== $ten || $searches !== 2) {
                throw new RuntimeException("Unexpected {$name} admission for {$reason}.");
            }
            $bypasses = array_filter($events, static fn ($event) => $event['outcome'] === 'bypass'
                && ($event['reason'] ?? null) === $reason && ($event['payload_rows'] ?? null) === 10
                && ($reason !== 'max_bytes' || ($event['payload_bytes'] ?? null) === $bytes));
            if (count($bypasses) !== 2) {
                throw new RuntimeException("Missing {$name} bypass metrics for {$reason}.");
            }
            $report['bypass'][$name][$reason] = ['events' => count($bypasses), 'searches' => $searches];
        }
    }
} finally {
    try {
        if ($indices->exists($index)) {
            if (($indices->getMapping($index)[$index]['mappings']['_meta']['owner'] ?? null) !== $owner) {
                throw new RuntimeException('Benchmark index identity changed. Cleanup refused.');
            }
            $indices->delete($index);
        }
    } finally {
        $cursor = null;
        do {
            $keys = $connection->scan($cursor, $prefix . '*', 100);
            if ($keys) {
                $connection->del($keys);
            }
        } while ($cursor !== 0);
    }
}
echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
