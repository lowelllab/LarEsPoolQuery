<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\BulkManager;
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

/** 允许同时存在元数据事件，但每次被测写入必须只提交一次。 */
function writeEvent(array $events, string $operation, int $status, bool $confirmed): array
{
    $writes = array_values(array_filter($events, static fn ($e) => $e['operation'] === $operation));
    ensure(count($writes) === 1, "Expected exactly one {$operation} request.");
    $event = $writes[0];
    ensure($event['attempts'] === 1 && $event['retries'] === 0
        && $event['status'] === $status && $event['write_confirmed'] === $confirmed
        && $event['transport_outcome'] === ($status < 400 ? 'success' : 'failure')
        && $event['outcome'] === ($confirmed ? 'success' : 'failure'),
        "Unexpected {$operation} request telemetry for HTTP {$status}.");
    return $event;
}

function verifyCreated(array $response, string $id, int $copies): void
{
    // 未分配的副本没有执行写入，不能算作 ES 明确报告的 failed 分片。
    ensure($response['_id'] === $id && $response['result'] === 'created'
        && $response['_shards']['total'] === 3 && $response['_shards']['successful'] === $copies
        && $response['_shards']['failed'] === 0, "Unexpected shard response for {$id}.");
}

$index = (string) getenv('ES_TEST_INDEX');
$password = getenv('ES_PASSWORD');
ensure(preg_match('/^lowell_esqb_test_tls_[a-f0-9]{16}$/D', $index)
    && $password && is_file('/ca/ca.crt'), 'Invalid disposable cluster settings.');

// 轮询存活节点的分片和投票状态，不依赖容器启动顺序。
$health = curl_init('https://es2:9200/_cluster/health?level=indices');
curl_setopt_array($health, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CAINFO => '/ca/ca.crt',
    CURLOPT_USERPWD => 'elastic:' . $password,
]);
$waitForHealth = static function (int $nodes, int $stableSeconds = 0, bool $withIndex = true) use ($health, $index): void {
    $deadline = hrtime(true) + 180_000_000_000;
    $stableSince = null;
    $status = $nodes === 3 ? 'green' : 'yellow';
    do {
        $data = json_decode((string) curl_exec($health), true);
        $now = hrtime(true);
        $shards = $data['indices'][$index] ?? [];
        $indexReady = !$withIndex || (($shards['status'] ?? null) === $status
            && $shards['active_primary_shards'] === 1 && $shards['active_shards'] === $nodes
            && $shards['unassigned_shards'] === 3 - $nodes);
        if ($indexReady && curl_getinfo($health, CURLINFO_RESPONSE_CODE) === 200 && ($data['number_of_nodes'] ?? 0) === $nodes
            && $data['number_of_data_nodes'] === $nodes && $data['status'] === $status
            && $data['initializing_shards'] === 0 && $data['relocating_shards'] === 0) {
            $stableSince ??= $now;
            if ($now - $stableSince >= $stableSeconds * 1_000_000_000) {
                return;
            }
        } else {
            $stableSince = null;
        }
        ensure($now < $deadline, "Timed out waiting for {$nodes} nodes and {$status} health.");
        sleep(2);
    } while (true);
};
// 启动时集群可能在安全索引建立前短暂变绿。先确认认证和分片持续就绪，再验证连接池。
$waitForHealth(3, stableSeconds: 10, withIndex: false);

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
$bulk = new BulkManager($client, defaultRefresh: true);
$indices->create($index, [
    'settings' => [
        'number_of_shards' => 1, 'number_of_replicas' => 2,
        'index.unassigned.node_left.delayed_timeout' => '0s',
    ],
    'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
]);
$all = ['wait_for_active_shards' => 'all', 'include_write_effects' => true];
verifyCreated($docs->create($index, 'before', ['rank' => 1], $all), 'before', 3);
$query = (new QueryBuilder($client, $index, ['throw_exceptions' => true]))->orderBy('rank');
$verifyIds = static function (array $expected) use ($query): void {
    // 用同一构建器覆盖完整一轮，逐次核对有序 ID，防止漏读、重复或读到旧结果。
    for ($i = 0; $i < 3; ++$i) {
        ensure($query->get()->pluck('_id')->all() === $expected, 'Failover document ID mismatch.');
    }
};
$verifyIds(['before']);
// 首次写入还可能异步建立安全与日志系统索引，确认整个集群稳定后才停机。
$waitForHealth(3, 10);
printf("ES %s healthy: SDK %s, TLS hostname mismatch rejected, 3 nodes green, 3/3 copies written.\nSTOP es1\n",
    $version, InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch'));
fflush(STDOUT);

// 集群可能先摘除节点再关闭其 HTTP 监听，等待幸存节点稳定后才验证读重试。
$waitForHealth(2, 4);
$events = [];
$verifyIds(['before']);
$retries = array_filter($events, static fn ($e) => $e['operation'] === 'search'
    && $e['outcome'] === 'success' && $e['attempts'] >= 2
    && in_array($e['retry_reason'], ['connection', 'timeout'], true));
ensure($retries !== [], 'No successful read retry after node loss.');
$verifyPool(['es2', 'es3']);
printf("ES %s outage: 2 nodes yellow, 1 replica unassigned, successful retried reads=%d.\n", $version, count($retries));

// wait_for_active_shards=all 在黄态不能满足。单条返回 HTTP 503，Bulk 为 HTTP 200 内的逐项 503。
// SDK 仍应保守地标记结果未知，绝不重放；独立读回才能判断本次测试文档是否存在。
$strict = $all + ['timeout' => '1s'];
$events = [];
$blocked = false;
try {
    $docs->create($index, 'blocked', ['rank' => 10], $strict);
} catch (Throwable) {
    $blocked = true;
}
ensure($blocked, 'Expected a write exception with a missing replica.');
$event = writeEvent($events, 'create', 503, false);
ensure($event['error_type'] === 'server' && $event['write_effects']['unknown'] === 1,
    'Single 503 must have unknown effects.');
$events = [];
$result = $bulk->createMany($index, [['id' => 'blocked-bulk', 'document' => ['rank' => 11]]], $strict);
$event = writeEvent($events, 'bulk', 200, false);
$item = $result['items'][0]['create'];
ensure($result['errors'] && $result['failed_offsets'] === [0] && $item['status'] === 503
    && $item['error']['type'] === 'unavailable_shards_exception' && $event['bulk_failed'] === 1
    && $event['write_effects'] === $result['write_effects'] && $result['write_effects']['unknown'] === 1,
    'Bulk 503 must have unknown effects.');
ensure(!$docs->exists($index, 'blocked') && !$docs->exists($index, 'blocked-bulk'), 'Unexpected strict write.');
printf("ES %s strict: create HTTP 503, bulk HTTP 200/item 503, both unknown, no retries, both IDs absent.\n", $version);

// 换用独立 ID 允许写入主分片和一个活动副本，核对原始响应和请求事件。
$available = ['wait_for_active_shards' => 2, 'include_write_effects' => true];
$events = [];
$result = $docs->create($index, 'during', ['rank' => 2], $available);
verifyCreated($result, 'during', 2);
$event = writeEvent($events, 'create', 201, true);
ensure($event['failed_shards'] === 0 && $event['write_effects'] === $result['write_effects']
    && $result['write_effects']['created'] === 1, 'Unexpected create effects.');
$events = [];
$result = $bulk->createMany($index, [['id' => 'during-bulk', 'document' => ['rank' => 3]]], $available);
verifyCreated($result['items'][0]['create'], 'during-bulk', 2);
$event = writeEvent($events, 'bulk', 200, true);
ensure(!$result['errors'] && $event['bulk_succeeded'] === 1 && $event['failed_shards'] === 0
    && $event['write_effects'] === $result['write_effects'] && $result['write_effects']['created'] === 1,
    'Unexpected bulk effects.');
$verifyIds(['before', 'during', 'during-bulk']);
printf("ES %s available: create and bulk confirmed on 2/3 copies, failed_shards=0, no retries.\nSTART es1\n", $version);
fflush(STDOUT);

$waitForHealth(3);
$verifyPool(['es1', 'es2', 'es3']);
$verifyIds(['before', 'during', 'during-bulk']);
verifyCreated($docs->create($index, 'after', ['rank' => 4], $all), 'after', 3);
$ids = ['before', 'during', 'during-bulk', 'after'];
$verifyIds($ids);
// 请求抵达某个协调节点不保证读取它的分片；逐个限定实际执行搜索的节点。
foreach (['es1', 'es2', 'es3'] as $node) {
    $result = $client->search([
        'index' => $index, 'preference' => "_only_nodes:{$node}", 'body' => ['sort' => ['rank']],
    ]);
    ensure($result['_shards']['successful'] === 1 && $result['_shards']['failed'] === 0
        && array_column($result['hits']['hits'], '_id') === $ids, "Incorrect recovered data on {$node}.");
}
$indices->delete($index);
printf("ES %s recovered: same SDK client reached 3 green nodes, 3/3 copies written, 4 ordered IDs on each node.\n", $version);
