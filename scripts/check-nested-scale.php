<?php

declare(strict_types=1);

use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

if (getenv('ES_INTEGRATION') !== '1' || !getenv('ES_HOSTS') || !getenv('ES_PASSWORD')) {
    throw new RuntimeException('Set ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD for a disposable test cluster.');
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

// 每组预热一次。构建包含 DSL 编译和编码，查询计时只含发送已构建请求及接收、解码响应。
function nestedMedianMs(int $samples, callable $run): float
{
    $run();
    $times = [];
    for ($i = 0; $i < $samples; ++$i) {
        $start = hrtime(true);
        $run();
        $times[] = hrtime(true) - $start;
    }
    sort($times, SORT_NUMERIC);
    return round($times[intdiv($samples, 2)] / 1e6, 4);
}

$index = 'lowell_esqb_test_nested_' . bin2hex(random_bytes(8));
$owner = bin2hex(random_bytes(16));
$indices = new IndexManager($client);
$build = static function (array $values, string $mode, bool $scoring = false) use ($client, $index): QueryBuilder {
    $query = new QueryBuilder($client, $index, [
        'skip_bootstrap' => true,
        'optimization' => ['merge_nested_terms' => $mode === 'merged'],
    ]);
    $query->orderBy('rank');
    if ($mode === 'explicit') {
        return $query->whereNestedIn('attrs', ['code' => 'C'], 'opt', $values);
    }
    return $query->where(static function (QueryBuilder $group) use ($values): void {
        foreach ($values as $value) {
            $group->whereNested('attrs', static fn ($child) => $child
                ->where('code', 'term', 'C')->where('opt', 'term', $value), 'should');
        }
    }, boolean: $scoring ? 'must' : 'filter');
};

$cases = [];
$sizes = [10, 100, 500, 1000];
try {
    $indices->create($index, [
        'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
        'mappings' => ['_meta' => ['owner' => $owner], 'properties' => [
            'rank' => ['type' => 'integer'],
            'attrs' => ['type' => 'nested', 'properties' => [
                'code' => ['type' => 'keyword'], 'opt' => ['type' => 'integer'],
            ]],
        ]],
    ]);
    // 文档 1 同时命中两个计分分支；文档 2 的 code 和 opt 分属不同的子对象，不能命中。
    $fixtures = [
        1 => [['code' => 'C', 'opt' => 1], ['code' => 'C', 'opt' => 3]],
        2 => [['code' => 'D', 'opt' => 3], ['code' => 'C', 'opt' => 2000]],
        3 => [['code' => 'C', 'opt' => 9]],
    ];
    foreach ($sizes as $last) {
        $fixtures[$last] = [['code' => 'C', 'opt' => $last]];
    }
    $documents = [];
    foreach ($fixtures as $rank => $attrs) {
        $documents[] = ['id' => $rank, 'document' => compact('rank', 'attrs')];
    }
    $result = (new BulkManager($client))->createMany($index, $documents, ['refresh' => true]);
    if ($result['errors'] || $result['succeeded'] !== count($documents)) {
        throw new RuntimeException('Failed to load nested fixtures.');
    }

    $expected = ['1', '3'];
    foreach ($sizes as $n) {
        $expected[] = (string) $n;
        $values = range(1, $n);
        foreach (['expanded', 'merged', 'explicit'] as $mode) {
            $query = $build($values, $mode);
            $stats = $query->queryStats();
            $expanded = $mode === 'expanded';
            if ($stats['nested_count'] !== ($expanded ? $n : 1)
                || $stats['terms_count'] !== ($expanded ? 0 : 1)
                || $stats['terms_values'] !== ($expanded ? 0 : $n)
                || (!$expanded && $stats['optimized_bytes'] >= $cases[$n]['expanded']['bytes'])) {
                throw new RuntimeException("Unexpected {$mode} DSL for {$n} candidates.");
            }
            $case = [
                'bytes' => $stats['optimized_bytes'], 'nested' => $stats['nested_count'],
                'terms_values' => $stats['terms_values'],
                'build_ms' => nestedMedianMs(11, static fn () => $build($values, $mode)->toDslJson()),
            ];
            // 先通过构建器验证实际执行路径。只允许展开组的 ES 子句数上限阻止对照查询。
            try {
                $ids = $query->get()->pluck('_id')->all();
            } catch (Throwable $error) {
                if (!$expanded || $error->getCode() !== 400
                    || !preg_match('/maxClauseCount is set to (\d+)/i', $error->getMessage(), $matches)) {
                    throw $error;
                }
                $cases[$n][$mode] = $case + [
                    'ids' => null, 'search_ms' => null, 'rejection' => 'too_many_clauses', 'clause_limit' => (int) $matches[1],
                ];
                continue;
            }
            if ($ids !== $expected || $query->count() !== count($expected)) {
                throw new RuntimeException("Unexpected {$mode} hits for {$n} candidates: " . json_encode($ids));
            }
            $body = json_decode($query->toDslJson(), true, 512, JSON_THROW_ON_ERROR);
            $params = ['index' => $index, 'body' => $body, 'request_cache' => false];
            $duration = nestedMedianMs(5, static function () use ($client, $params, $expected): void {
                $response = $client->search($params);
                ResponseGuard::assertComplete($response);
                if (array_column($response['hits']['hits'], '_id') !== $expected) {
                    throw new RuntimeException('Measured search returned different hits.');
                }
            });
            $cases[$n][$mode] = $case + ['ids' => $ids, 'search_ms' => $duration, 'clause_limit' => null];
        }
    }

    // 计分时两个独立的 nested 命中对同一主文档有叠加贡献，不能被一个 terms 取代。
    $scoring = [];
    foreach (['expanded', 'merged'] as $mode) {
        $query = $build(range(1, 10), $mode, true);
        $body = json_decode($query->toDslJson(), true, 512, JSON_THROW_ON_ERROR);
        $body['track_scores'] = true;
        $response = $client->search(['index' => $index, 'body' => $body]);
        ResponseGuard::assertComplete($response);
        $hits = $response['hits']['hits'];
        $scores = array_column($hits, '_score');
        if ($query->queryStats()['nested_count'] !== 10 || array_column($hits, '_id') !== ['1', '3', '10']
            || count($scores) !== 3 || !($scores[0] > $scores[1] && $scores[1] > 0)) {
            throw new RuntimeException("Unexpected scoring behavior for {$mode}.");
        }
        $scoring[$mode] = $scores;
    }
    if ($scoring['expanded'] !== $scoring['merged']) {
        throw new RuntimeException('Enabling nested merging changed document scores.');
    }
} finally {
    if ($indices->exists($index)) {
        if (($indices->getMapping($index)[$index]['mappings']['_meta']['owner'] ?? null) !== $owner) {
            throw new RuntimeException('Nested test index identity changed. Cleanup refused.');
        }
        $indices->delete($index);
    }
}
echo json_encode([
    'server' => $server, 'sdk' => EsClientFactory::sdkVersion($client), 'cases' => $cases,
    'scoring' => $scoring, 'median_samples' => ['build' => 11, 'search' => 5],
], JSON_THROW_ON_ERROR), PHP_EOL;
