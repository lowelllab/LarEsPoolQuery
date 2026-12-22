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

$index = (string) getenv('ES_TEST_INDEX');
$password = getenv('ES_PASSWORD');
ensure(preg_match('/^lowell_esqb_test_tls_[a-f0-9]{16}$/D', $index)
    && $password && is_file('/ca/ca.crt'), 'Invalid disposable cluster settings.');

// 轮询存活节点的分片和投票状态，不依赖容器启动顺序。
$health = curl_init('https://es2:9200/_cluster/health');
curl_setopt_array($health, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CAINFO => '/ca/ca.crt',
    CURLOPT_USERPWD => 'elastic:' . $password,
]);
$waitForGreen = static function (int $nodes, int $stableSeconds = 0) use ($health): void {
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
        ensure($now < $deadline, "Timed out waiting for {$nodes} green nodes.");
        sleep(2);
    } while (true);
};
// 启动时集群可能在安全索引建立前短暂变绿。先确认认证和分片持续就绪，再验证连接池。
$waitForGreen(3, stableSeconds: 10);

$events = [];
$config = [
    'username' => 'elastic', 'password' => $password, 'ssl_verification' => true,
    'observability' => ['observer' => static function ($event) use (&$events): void {
        if ($event['type'] === 'request') {
            $events[] = $event;
        }
    }],
];
// wrong-name 指向健康的 es2。CA 相同，但该别名未在证书中声明。
$bad = EsClientFactory::fromConfig(['hosts' => ['https://wrong-name:9200'], 'retries' => 0] + $config);
try {
    $bad->info();
    throw new LogicException('Client accepted a hostname outside the certificate.');
} catch (Throwable $error) {
    ensure(end($events)['error_type'] === 'tls', 'Expected a TLS hostname failure.');
}

// 同一连接池从集群健康时一直运行到节点重新接收流量。info() 直接访问 SDK，绕过构建器缓存。
$client = EsClientFactory::fromConfig([
    'hosts' => ['https://es1:9200', 'https://es2:9200', 'https://es3:9200'],
] + $config);
$version = getenv('ES_TEST_SERVER_VERSION');
$cluster = null;
$verifyPool = static function (array $expected) use ($client, $version, &$cluster): void {
    // 7.17 的连接池在首次失败后有退避期，集群恢复绿色不代表客户端已恢复向 es1 发包。
    $deadline = hrtime(true) + 180_000_000_000;
    do {
        $seen = [];
        foreach ($expected as $_) {
            $info = $client->info();
            $cluster ??= $info['cluster_uuid'];
            ensure($cluster && $cluster !== '_na_' && $info['cluster_uuid'] === $cluster
                && $info['version']['number'] === $version && in_array($info['name'], $expected, true),
                'Unexpected node, cluster identity or version.');
            $seen[$info['name']] = true;
        }
        if (count($seen) === count($expected)) {
            return;
        }
        ensure(hrtime(true) < $deadline, 'Connection pool did not route to all expected nodes.');
        sleep(2);
    } while (true);
};
$verifyPool(['es1', 'es2', 'es3']);

$indices = new IndexManager($client);
$docs = new DocumentManager($client, defaultRefresh: true);
$indices->create($index, [
    'settings' => [
        'number_of_shards' => 1, 'number_of_replicas' => 1,
        'index.unassigned.node_left.delayed_timeout' => '0s',
    ],
    'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
]);
$docs->create($index, 'before', ['rank' => 1], ['wait_for_active_shards' => 'all']);
$query = (new QueryBuilder($client, $index, ['throw_exceptions' => true]))->orderBy('rank');
$verifyIds = static function (array $expected) use ($query): void {
    // 用同一构建器覆盖完整一轮，逐次核对有序 ID，防止漏读、重复或读到旧结果。
    for ($i = 0; $i < 3; ++$i) {
        ensure($query->get()->pluck('_id')->all() === $expected, 'Failover document ID mismatch.');
    }
};
$verifyIds(['before']);
// 首次写入还可能异步建立安全与日志系统索引，确认整个集群稳定后才停机。
$waitForGreen(3, 10);
printf("ES %s healthy: verified TLS and all 3 nodes.\nSTOP es1\n", $version);
fflush(STDOUT);

// 集群可能先摘除节点再关闭其 HTTP 监听，等待幸存节点稳定后才验证读重试。
$waitForGreen(2, 4);
$events = [];
$verifyIds(['before']);
$retries = array_filter($events, static fn ($e) => $e['operation'] === 'search'
    && $e['outcome'] === 'success' && $e['attempts'] >= 2
    && in_array($e['retry_reason'], ['connection', 'timeout'], true));
ensure($retries !== [], 'No successful read retry after node loss.');
$verifyPool(['es2', 'es3']);
// 只在读重试已隔离故障节点后写一次，不重放状态未知的写入。
$docs->create($index, 'during', ['rank' => 2], ['wait_for_active_shards' => 'all']);
$verifyIds(['before', 'during']);
printf("ES %s outage: 2 green nodes, %d retried reads, both IDs present.\nSTART es1\n", $version, count($retries));
fflush(STDOUT);

$waitForGreen(3);
$verifyPool(['es1', 'es2', 'es3']);
$verifyIds(['before', 'during']);
$docs->create($index, 'after', ['rank' => 3], ['wait_for_active_shards' => 'all']);
$verifyIds(['before', 'during', 'after']);
$indices->delete($index);
printf("ES %s recovered: same SDK client reached all 3 nodes, IDs before/during/after verified.\n", $version);
