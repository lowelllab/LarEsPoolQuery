<?php

declare(strict_types=1);

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

if (getenv('ES_INTEGRATION') !== '1' || !getenv('ES_HOSTS') || !getenv('ES_PASSWORD')) {
    throw new RuntimeException('Set ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD for a disposable test cluster.');
}
$calls = [];
$connection = [
    'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
    'observability' => ['observer' => static function (array $event) use (&$calls): void {
        if ($event['type'] === 'request') {
            $key = $event['operation'];
            $calls[$key] = ($calls[$key] ?? 0) + 1;
        }
    }],
];
$admin = EsClientFactory::fromConfig($connection);
$server = $admin->info()['version']['number'] ?? '';
if ((int) $server !== EsClientFactory::sdkMajor($admin)
    || (getenv('ES_TEST_SERVER_VERSION') && getenv('ES_TEST_SERVER_VERSION') !== $server)) {
    throw new RuntimeException('Unexpected Elasticsearch or SDK version.');
}
$indices = new IndexManager($admin);
$docs = new DocumentManager($admin, defaultRefresh: true);
$index = 'lowell_esqb_test_metadata_' . bin2hex(random_bytes(8));
$indices->create($index, [
    'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
    'mappings' => ['properties' => ['tenant' => ['type' => 'keyword']]],
]);
try {
    $report = [];
    foreach (['fixed', 'alternating', 'unique', 'mixed', 'wide'] as $case) {
        if ($case === 'wide') {
            $properties = [];
            for ($i = 0; $i < 256; ++$i) {
                $properties["field_{$i}"] = ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]];
            }
            $indices->putMapping($index, ['properties' => $properties]);
        }
        // 每组使用一个全新客户端，独立统计实际请求数，避免监控本身保留响应。
        $client = EsClientFactory::fromConfig($connection);
        $calls = [];
        gc_collect_cycles();
        $heap = memory_get_usage();
        memory_reset_peak_usage();
        for ($i = 0; $i < 120; ++$i) {
            $scope = match ($case) {
                'fixed' => 0,
                'alternating', 'mixed' => $i % 2,
                default => $i,
            };
            if ($case === 'mixed' && $i % 10 === 0) {
                $docs->index($index, 'sample', ['tenant' => (string) $scope]);
            }
            $options = $case === 'wide' ? ['mapping_cache_max_entries' => 8] : [];
            $query = new QueryBuilder($client, $index, ['cache_scope' => $scope] + $options);
            if (!$query->getHealth()) {
                throw new RuntimeException("Probe failed at {$case} #{$i}.");
            }
            unset($query);
        }
        $peak = memory_get_peak_usage() - $heap;
        gc_collect_cycles();
        $retained = memory_get_usage() - $heap;
        $stats = QueryBuilder::metadataCacheStats($client);
        $info = $stats['server_info'];
        $mapping = $stats['mapping'];
        $expected = match ($case) {
            // info 请求、Mapping 请求、保留 info、保留 Mapping、Mapping 失效次数
            'fixed' => [1, 1, 1, 1, 0],
            'alternating' => [2, 2, 2, 2, 0],
            'unique' => [120, 120, 32, 64, 0],
            'mixed' => [2, 24, 2, 2, 22],
            'wide' => [120, 120, 32, 8, 0],
        };
        $actual = [$calls['info'], $calls['getMapping'], $info['entries'], $mapping['entries'], $mapping['invalidations']];
        if ($actual !== $expected || $info['hits'] + $calls['info'] !== 120 || $mapping['hits'] + $calls['getMapping'] !== 120
            || $mapping['evictions'] + $mapping['invalidations'] + $mapping['entries'] !== $calls['getMapping']) {
            throw new RuntimeException("Unexpected {$case} counts " . json_encode([$calls, $stats]));
        }
        $status = is_readable('/proc/self/status') ? file_get_contents('/proc/self/status') : '';
        $rss = preg_match('/VmRSS:\s+(\d+) kB/', $status, $matches) ? (int) $matches[1] * 1024 : null;
        $report[$case] = compact('calls', 'stats') + [
            'heap_delta_bytes' => $retained, 'peak_extra_bytes' => $peak, 'rss_bytes' => $rss,
        ];
        unset($client);
    }
    // 绕过管理器模拟外部变更，不主动清理映射。复用旧实例时也须在首次推断前发现过期。
    $client = EsClientFactory::fromConfig($connection);
    $old = new QueryBuilder($client, $index, ['mapping_cache_ttl' => 1]);
    $admin->putMapping(['index' => $index, 'body' => ['properties' => ['code' => ['type' => 'keyword']]]]);
    $admin->index(['index' => $index, 'id' => 'new', 'body' => ['code' => 'New Item'], 'refresh' => true]);
    usleep(1_010_000);
    $query = $old->newQuery()->where('code', 'New Item');
    $ids = $query->get()->pluck('_id')->all();
    if ($ids !== ['new'] || !str_contains($query->toDslJson(), '"term"')
        || QueryBuilder::metadataCacheStats($client)['mapping']['expirations'] !== 1) {
        throw new RuntimeException('Expired mapping missed an external field change.');
    }
    echo json_encode(['server' => $server, 'builders_per_case' => 120, 'cases' => $report,
        'after_expiry_ids' => $ids], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $indices->delete($index);
}
