<?php

declare(strict_types=1);

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require '/app/vendor/autoload.php';

function ensure(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$phase = $argv[1] ?? '';
$index = (string) getenv('ES_TEST_INDEX');
$password = getenv('ES_PASSWORD');
ensure(in_array($phase, ['healthy', 'outage', 'recovered'], true)
    && preg_match('/^lowell_esqb_test_tls_[a-f0-9]{16}$/D', $index)
    && $password && is_file('/ca/ca.crt'), 'Invalid disposable cluster settings.');

// 轮询存活节点的分片和投票状态，不依赖容器启动顺序。
$nodes = $phase === 'outage' ? 2 : 3;
$health = curl_init('https://es2:9200/_cluster/health');
curl_setopt_array($health, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CAINFO => '/ca/ca.crt',
    CURLOPT_USERPWD => 'elastic:' . $password,
]);
$waitForGreen = static function (int $stableSeconds = 0) use ($health, $phase, $nodes): void {
    $deadline = hrtime(true) + 180_000_000_000;
    $greenSince = null;
    do {
        $data = json_decode((string) curl_exec($health), true);
        $now = hrtime(true);
        if (curl_getinfo($health, CURLINFO_RESPONSE_CODE) === 200 && ($data['number_of_nodes'] ?? 0) === $nodes
            && $data['number_of_data_nodes'] === $nodes && $data['status'] === 'green'
            && $data['initializing_shards'] === 0 && $data['relocating_shards'] === 0) {
            $greenSince ??= $now;
            if ($now - $greenSince >= $stableSeconds * 1_000_000_000) {
                return;
            }
        } else {
            $greenSince = null;
        }
        ensure($now < $deadline, "Timed out waiting for {$nodes} green nodes during {$phase}.");
        sleep(2);
    } while (true);
};
$waitForGreen();

$events = [];
$config = [
    'username' => 'elastic', 'password' => $password, 'ssl_verification' => true,
    'observability' => ['observer' => static function ($event) use (&$events): void {
        if ($event['type'] === 'request') {
            $events[] = $event;
        }
    }],
];
$active = ['https://es2:9200', 'https://es3:9200'];
if ($phase !== 'outage') {
    $active[] = 'https://es1:9200';
}
$cluster = null;
foreach ($active as $host) {
    $node = EsClientFactory::fromConfig(['hosts' => [$host], 'retries' => 0] + $config);
    $info = $node->info();
    $cluster ??= $info['cluster_uuid'];
    ensure($info['cluster_uuid'] === $cluster && $cluster !== '_na_'
        && $info['version']['number'] === getenv('ES_TEST_SERVER_VERSION')
        && $info['name'] === parse_url($host, PHP_URL_HOST), 'Seed identity or version mismatch.');
}

$client = EsClientFactory::fromConfig(['hosts' => $active] + $config);
$indices = new IndexManager($client);
$docs = new DocumentManager($client, defaultRefresh: true);
if ($phase === 'healthy') {
    // wrong-name 指向健康的 es2。CA 相同，但该别名未在证书中声明。
    $bad = EsClientFactory::fromConfig(['hosts' => ['https://wrong-name:9200'], 'retries' => 0] + $config);
    try {
        $bad->info();
        throw new LogicException('Client accepted a hostname outside the certificate.');
    } catch (Throwable $error) {
        ensure(end($events)['error_type'] === 'tls', 'Expected a TLS hostname failure.');
    }
    $indices->create($index, [
        'settings' => [
            'number_of_shards' => 1, 'number_of_replicas' => 1,
            'index.unassigned.node_left.delayed_timeout' => '0s',
        ],
        'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
    ]);
    $docs->create($index, 'before', ['rank' => 1], ['wait_for_active_shards' => 'all']);
    // 首次写入还可能异步建立安全与日志系统索引，确认整个集群稳定后才停机。
    $waitForGreen(10);
} elseif ($phase === 'outage') {
    // 使用包含已停机节点的原始种子。轮询起点会随机，覆盖一整轮才能断言确实发生了重试。
    $reader = EsClientFactory::fromConfig([
        'hosts' => ['https://es1:9200', ...$active], 'node_pool' => ['resurrect' => false],
    ] + $config);
    $events = [];
    for ($i = 0; $i < 4; ++$i) {
        $hits = $reader->search(['index' => $index, 'body' => ['query' => ['term' => ['rank' => 1]]]]);
        ensure(array_column($hits['hits']['hits'], '_id') === ['before'], 'Failover lost a committed document.');
    }
    ensure(count(array_filter($events, static fn ($e) => $e['operation'] === 'search'
        && $e['outcome'] === 'success' && $e['attempts'] >= 2 && $e['retry_reason'] === 'connection')) > 0,
        'No successful read retry after node loss.');
    // 新写入显式只发给可用节点，避免把未知写入状态当成可重试。
    $docs->create($index, 'during', ['rank' => 2], ['wait_for_active_shards' => 'all']);
} else {
    $recovered = EsClientFactory::fromConfig(['hosts' => ['https://es1:9200'], 'retries' => 0] + $config);
    $rows = (new QueryBuilder($recovered, $index))->orderBy('rank')->get();
    ensure($rows->pluck('_id')->all() === ['before', 'during'], 'Rejoined node did not see both writes.');
    $indices->delete($index);
}
printf("ES %s %s: %d green nodes with verified TLS, checks passed.\n", getenv('ES_TEST_SERVER_VERSION'), $phase, $nodes);
