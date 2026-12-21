<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

// 只在隔离测试集群运行。每个样本新建构建器，复用连接和已预热的 mapping。
if (getenv('ES_INTEGRATION') !== '1' || !getenv('ES_PASSWORD') || !getenv('ES_HOSTS')) {
    throw new RuntimeException('Set ES_INTEGRATION=1, ES_HOSTS, ES_PASSWORD for a disposable test cluster.');
}
$samples = filter_var($argv[1] ?? 100, FILTER_VALIDATE_INT, ['options' => ['min_range' => 20, 'max_range' => 10000]]);
if ($samples === false) {
    throw new InvalidArgumentException('Pass a sample count between 20 and 10000.');
}
$operations = [];
$client = EsClientFactory::fromConfig([
    'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'cache_repository' => new Repository(new ArrayStore()),
    'observability' => ['observer' => static function (array $event) use (&$operations): void {
        if ($event['type'] === 'request') {
            $name = $event['operation'];
            $operations[$name] = ($operations[$name] ?? 0) + 1;
        }
    }],
]);
$index = 'lowell_esqb_test_bench_' . bin2hex(random_bytes(8));
$indices = new IndexManager($client);
$indices->create($index, [
    'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
    'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
]);
try {
    $rows = array_map(static fn ($n) => ['id' => $n, 'document' => ['rank' => $n]], range(1, 100));
    $result = (new BulkManager($client))->indexMany($index, $rows, ['refresh' => true]);
    if ($result['succeeded'] !== count($rows)) {
        throw new RuntimeException('Benchmark fixture incomplete.');
    }
    $report = [
        'server' => $client->info()['version']['number'],
        'sdk' => EsClientFactory::sdkVersion($client),
        'samples' => $samples,
    ];
    $query = static fn () => (new QueryBuilder($client, $index))->where('rank', '>=', 1)->orderBy('rank');
    $cases = [
        'get' => static fn () => $query()->take(10)->get()->all(),
        'cached' => static fn () => $query()->take(10)->withCache()->get()->all(),
        'paginate' => static function () use ($query) {
            $page = $query()->paginate(10, 1);
            if ($page->total() !== 100) {
                throw new RuntimeException('Invalid total.');
            }
            return $page->items();
        },
        'simplePaginate' => static function () use ($query) {
            $page = $query()->simplePaginate(10, 1);
            if (!$page->hasMorePages()) {
                throw new RuntimeException('Missing next page.');
            }
            return $page->items();
        },
    ];
    foreach ($cases as $case => $read) {
        $durations = array_fill(0, $samples, 0);
        for ($i = -10; $i < $samples; ++$i) {
            if ($i === 0) {
                gc_collect_cycles();
                $operations = [];
                $memory = memory_get_usage();
                memory_reset_peak_usage();
            }
            $start = hrtime(true);
            $items = $read();
            if ($i >= 0) {
                $durations[$i] = hrtime(true) - $start;
            }
            if (array_column($items, 'rank') !== range(1, 10)) {
                throw new RuntimeException("Unexpected results in {$case}.");
            }
            unset($items);
        }
        $peak = memory_get_peak_usage() - $memory;
        gc_collect_cycles();
        $retained = memory_get_usage() - $memory;
        sort($durations);
        $report['cases'][$case] = [
            'requests' => $operations,
            'p50_ms' => round($durations[(int) ceil(0.50 * $samples) - 1] / 1e6, 3),
            'p95_ms' => round($durations[(int) ceil(0.95 * $samples) - 1] / 1e6, 3),
            'peak_extra_bytes' => $peak,
            'retained_bytes' => $retained,
        ];
    }
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
} finally {
    $indices->delete($index);
}
