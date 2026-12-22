<?php

declare(strict_types=1);

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

// 只接受显式的数据量。索引名和清理标识均由本次进程生成，不能指定已有目标。
if (getenv('ES_INTEGRATION') !== '1' || !getenv('ES_HOSTS') || !getenv('ES_PASSWORD')) {
    throw new RuntimeException('Set ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD for a disposable test cluster.');
}
$total = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
$size = filter_var($argv[2] ?? 2000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 100, 'max_range' => 5000]]);
if ($argc > 3 || $total === false || $size === false) {
    throw new InvalidArgumentException('Usage: php scripts/check-pagination-load.php <documents 1..1000000> [batch/page size 100..5000]');
}

$requests = $latencies = [];
$client = EsClientFactory::fromConfig([
    'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
    'observability' => ['observer' => static function (array $event) use (&$requests, &$latencies): void {
        if ($event['type'] !== 'request') {
            return;
        }
        $name = $event['operation'];
        $requests[$name] = ($requests[$name] ?? 0) + 1;
        if ($name === 'bulk' || $name === 'search') {
            $latencies[] = $event['duration_ms'];
        }
    }],
]);
$server = $client->info()['version']['number'] ?? '';
if ((int) $server !== EsClientFactory::sdkMajor($client)
    || (getenv('ES_TEST_SERVER_VERSION') && getenv('ES_TEST_SERVER_VERSION') !== $server)) {
    throw new RuntimeException('Unexpected Elasticsearch or SDK version.');
}

// 分位数针对当前阶段的 bulk 或 search 适配器调用。整段耗时另计，包含 PHP 生成或逐行验证数据的时间。
$measure = static function (callable $run) use (&$requests, &$latencies, $total): array {
    $requests = $latencies = [];
    gc_collect_cycles();
    $base = memory_get_usage();
    memory_reset_peak_usage();
    $start = hrtime(true);
    $processed = $run();
    $seconds = (hrtime(true) - $start) / 1e9;
    $peak = memory_get_peak_usage();
    if ($processed !== $total || !$latencies) {
        throw new RuntimeException("Expected {$total} documents and request timings, processed {$processed}.");
    }
    sort($latencies, SORT_NUMERIC);
    $percentile = static fn (float $p) => $latencies[(int) ceil(count($latencies) * $p) - 1];
    return [
        'documents' => $processed, 'seconds' => round($seconds, 4), 'docs_per_second' => round($processed / $seconds, 1),
        'requests' => $requests, 'peak_bytes' => $peak, 'peak_extra_bytes' => $peak - $base,
        'p50_ms' => $percentile(0.50), 'p95_ms' => $percentile(0.95), 'p99_ms' => $percentile(0.99),
    ];
};

$index = 'lowell_esqb_test_load_' . bin2hex(random_bytes(8));
$owner = bin2hex(random_bytes(16));
$indices = new IndexManager($client);
try {
    $indices->create($index, [
        'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0, 'refresh_interval' => '-1'],
        'mappings' => ['_meta' => ['owner' => $owner], 'properties' => ['rank' => ['type' => 'integer']]],
    ]);
    $write = $measure(static function () use ($client, $index, $indices, $total, $size): int {
        $rows = (static function () use ($total): Generator {
            for ($rank = 1; $rank <= $total; ++$rank) {
                yield ['action' => 'create', 'id' => "doc-{$rank}", 'document' => ['rank' => $rank]];
            }
        })();
        $written = 0;
        $options = ['refresh' => false, 'require_physical_index' => true];
        foreach ((new BulkManager($client))->executeBatches($index, $rows, $options, $size) as $batch) {
            if ($batch['errors']) {
                throw new RuntimeException("Bulk failed after {$written} documents.");
            }
            $written += $batch['succeeded'];
            unset($batch);
        }
        $indices->refresh($index);
        return $written;
    });
    $pit = $measure(static function () use ($client, $index, $size): int {
        $query = (new QueryBuilder($client, $index))->orderBy('rank');
        $checked = 0;
        foreach ($query->pitIterator($size, strict: true) as $row) {
            ++$checked;
            $sort = $row['_sort'] ?? [];
            if (($row['_id'] ?? null) !== "doc-{$checked}" || ($row['rank'] ?? null) !== $checked
                || count($sort) !== 2 || $sort[0] !== $checked || !is_int($sort[1])) {
                throw new RuntimeException("Missing, repeated or out-of-order PIT hit at position {$checked}.");
            }
        }
        return $checked;
    });
    // 严格模式已知精确总数，最后一页恰好满页时无需再请求空页。
    if (($write['requests']['bulk'] ?? 0) !== (int) ceil($total / $size)
        || ($pit['requests']['search'] ?? 0) !== (int) ceil($total / $size)
        || ($pit['requests']['openPointInTime'] ?? 0) !== 1 || ($pit['requests']['closePointInTime'] ?? 0) !== 1) {
        throw new RuntimeException('Unexpected bulk or PIT request counts.');
    }
} finally {
    // 建索引超时也可能已生效。仅清理仍保留本次标识的物理索引。
    if ($indices->exists($index)) {
        if (($indices->getMapping($index)[$index]['mappings']['_meta']['owner'] ?? null) !== $owner) {
            throw new RuntimeException('Load test index identity changed. Cleanup refused.');
        }
        $indices->delete($index);
    }
}
echo json_encode([
    'server' => $server, 'sdk' => EsClientFactory::sdkVersion($client),
    'strict' => true, 'batch_and_page_size' => $size, 'write' => $write, 'pit' => $pit,
], JSON_THROW_ON_ERROR), PHP_EOL;
