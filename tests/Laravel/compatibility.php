<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\TelemetryObserver;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/releases.php';

const ORDINALS = [
    'a' => '18446744073709551611', 'b' => '18446744073709551612',
    'c' => '18446744073709551613', 'd' => '18446744073709551614',
];

function verify(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

final class ProbeObserver implements TelemetryObserver
{
    public int $searches = 0;
    public int $getHits = 0;
    public int $pageHits = 0;

    public function __invoke(array $event): void
    {
        if ($event['type'] === 'request' && $event['operation'] === 'search') {
            ++$this->searches;
        }
        if ($event['outcome'] === 'hit') {
            match ($event['operation']) {
                'cache.get' => ++$this->getHits,
                'cache.paginate' => ++$this->pageHits,
                default => null,
            };
        }
    }
}

// 每次切换 Composer 版本都重新验证物理索引和独立的随机标记。仅知道 run ID 无权删除同名索引。
function checkOwner(IndexManager $indices, string $index, string $file): void
{
    $token = is_file($file) ? file_get_contents($file) : '';
    verify(is_string($token) && preg_match('/^[a-f0-9]{32}$/D', $token) === 1, 'Missing index ownership token.');
    $mapping = $indices->getMapping($index);
    verify(array_keys($mapping) === [$index] && ($mapping[$index]['mappings']['_meta']['esqb_probe'] ?? null) === $token,
        'The index does not belong to this probe.');
}

function createFixture(IndexManager $indices, string $index, string $file): void
{
    verify(!$indices->exists($index), 'Refusing to use an existing index.');
    $token = bin2hex(random_bytes(16));
    $handle = fopen($file, 'x');
    verify($handle !== false && fwrite($handle, $token) === strlen($token) && fclose($handle),
        'Cannot reserve a unique run ID.');
    $indices->create($index, [
        'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
        'mappings' => [
            '_meta' => ['esqb_probe' => $token],
            'properties' => [
                'rank' => ['type' => 'integer'],
                'ordinal' => ['type' => 'unsigned_long'],
                'sku' => ['type' => 'keyword'],
                'state' => ['type' => 'keyword'],
                'sort' => ['type' => 'keyword'],
                'meta' => ['properties' => ['label' => ['type' => 'keyword']]],
            ],
        ],
    ]);
}

function cleanup(IndexManager $indices, string $index, string $file): void
{
    if ($indices->exists($index)) {
        checkOwner($indices, $index, $file);
        $indices->delete($index);
        verify(!$indices->exists($index), 'Index cleanup failed.');
    }
    if (is_file($file)) {
        cache()->forget('esqb_probe:' . $index);
        verify(unlink($file), 'Could not remove ownership token.');
    }
}

function checkOrdinals(QueryBuilder $builder, bool $candidate): bool
{
    $query = $builder->orderBy('ordinal');
    $rows = $query->get();
    verify($rows->pluck('_id')->all() === array_keys(ORDINALS), 'Incorrect unsigned_long order.');
    // 旧 SDK 可能把这四个相邻值解成同一个浮点数，不能用它们作为续页边界。
    $exact = $rows->pluck('_sort.0')->all() === array_values(ORDINALS);
    if ($candidate) {
        verify($exact && $query->searchAfter($rows[1]['_sort'])->take(2)->get()->pluck('_id')->all() === ['c', 'd'],
            'Release lost precision at an unsigned_long cursor boundary.');
    }
    return $exact;
}

function checkProjection(QueryBuilder $builder, bool $candidate): void
{
    // v1.0.0 对空列返回整个文档、忽略点路径别名。新版拒绝空列及保留名称，并提升点路径。
    foreach ([[], ['sku as _id']] as $fields) {
        try {
            $query = (clone $builder)->select($fields);
        } catch (InvalidArgumentException) {
            verify($candidate, 'Unexpected rejection by v1.0.0.');
            continue;
        }
        verify(!$candidate, 'Release accepted an unsafe projection.');
        if (!$fields) {
            verify($query->find('a')['state'] === 'visible', 'Unexpected v1.0.0 empty projection.');
        }
    }
    $row = $builder->find('a', ['meta.label as title']);
    verify($row !== null && !isset($row['state']) && ($candidate
        ? $row['title'] === 'label-a' && !isset($row['meta'])
        : $row['meta']['label'] === 'label-a' && !isset($row['title'])), 'Unexpected dotted alias contract.');
}

function checkReads(QueryBuilder $query, array $ids, bool $cache, ProbeObserver $observer): void
{
    $rows = $query->get();
    verify($rows->pluck('_id')->all() === $ids, 'Incorrect document order.');
    foreach ($rows as $row) {
        $id = $row['_id'];
        verify($row['code'] === $id && !isset($row['sku']) && !isset($row['state'])
            && $row['sort'] === "business-$id" && $row['_sort'] === [$row['rank'], $id],
            'Projection or sort metadata mismatch.');
    }

    $searches = $observer->searches;
    $hits = $observer->getHits;
    verify($query->get()->all() === $rows->all()
        && (clone $query)->skip(1)->take(1)->get()->pluck('_id')->all() === [$ids[1]],
        'Repeated read or full-result slice changed.');
    verify($observer->searches === $searches + ($cache ? 0 : 2) && $observer->getHits === $hits + ($cache ? 2 : 0),
        'Unexpected search or full-result cache behavior.');

    foreach (array_chunk($ids, 2) as $offset => $expected) {
        $page = $query->paginate(2, $offset + 1);
        verify($page->total() === count($ids) && array_column($page->items(), '_id') === $expected,
            'Incorrect page content or total.');
        $pageHits = $observer->pageHits;
        verify($query->paginate(2, $offset + 1)->items() === $page->items()
            && $observer->pageHits === $pageHits + (int) $cache, 'Unexpected pagination cache behavior.');
    }
}

/** @return list<array{QueryBuilder, bool}> */
function queryMatrix(Application $app, string $index): array
{
    $queries = [];
    foreach ([QueryBuilder::class, EsQueryBuilderIntegrated::class] as $class) {
        foreach ([false, true] as $optimize) {
            foreach ([false, true] as $cache) {
                $query = $app->make($class);
                verify($query->getCurrentIndex() === $index && $query->newQuery()::class === $class,
                    'Builder resolved the wrong index or lost its concrete class.');
                // 重复 filter 确保优化开关确实改变请求，rank 相同的两行跨越分页边界。
                $query->where('state', 'term', 'visible', 'filter')->where('state', 'term', 'visible', 'filter')
                    ->select('sku as code', 'rank', 'sort')->orderBy('rank')->orderBy('sku')
                    ->withCache($cache)->cacheFullResult()->optimizeDsl($optimize);
                verify(($query->toDslJson() !== $query->toDslJson(optimized: false)) === $optimize,
                    'DSL optimization did not follow the requested mode.');
                $queries[] = [$query, $cache];
            }
        }
    }
    return $queries;
}

function runProbe(string $phase, string $run, ?string $baseline): array
{
    verify(getenv('ES_INTEGRATION') === '1' && getenv('ES_HOSTS') && getenv('ES_PASSWORD'),
        'Expected ES_INTEGRATION=1, ES_HOSTS and ES_PASSWORD for a disposable cluster.');
    $app = require __DIR__ . '/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if ($phase !== 'cleanup') {
        verify($app->configurationIsCached() && $app->environment('testing'), 'Expected cached testing configuration.');
    }
    $prefix = 'lowell_esqb_test_upgrade_';
    $index = $prefix . $run;
    $file = __DIR__ . '/storage/' . $index . '.owner';
    config([
        'elasticsearch.prefix' => $prefix,
        'elasticsearch.default_index' => $run,
        'elasticsearch.client.hosts' => array_map('trim', explode(',', getenv('ES_HOSTS'))),
        'elasticsearch.client.username' => getenv('ES_USERNAME') ?: 'elastic',
        'elasticsearch.client.password' => getenv('ES_PASSWORD'),
        'elasticsearch.client.ssl_verification' => getenv('ES_SSL_VERIFICATION') === false ? true : getenv('ES_SSL_VERIFICATION'),
    ]);
    $observer = new ProbeObserver();
    $app->instance(TelemetryObserver::class, $observer);
    $client = $app->make(EsClientInterface::class);
    $server = $client->info()['version']['number'] ?? '';
    $sdk = InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch');
    verify((int) $server === EsClientFactory::sdkMajor($client)
        && (!getenv('ES_TEST_SERVER_VERSION') || getenv('ES_TEST_SERVER_VERSION') === $server),
        'Unexpected server version or SDK.');
    $package = InstalledVersions::getPrettyVersion('lowell/laravel-es-query-builder');
    $result = compact('phase', 'baseline', 'index', 'server', 'sdk', 'package') + ['laravel' => Application::VERSION];
    $indices = $app->make(IndexManager::class);
    if ($phase === 'cleanup') {
        cleanup($indices, $index, $file);
        return $result + ['cleaned' => true];
    }

    $candidate = in_array($phase, ['preview', 'candidate', 'fresh'], true);
    $write = in_array($phase, ['candidate', 'fresh'], true);
    $modern = $candidate || $baseline !== '1.0.0';
    $newConfig = $write || $baseline !== '1.0.0';
    if (!$candidate) {
        verify(InstalledVersions::getReference('lowell/laravel-es-query-builder') === RELEASE_COMMITS[$baseline],
            'The installed baseline or rollback does not match the published commit.');
    }
    verify(ltrim($package, 'v') === ($candidate ? CANDIDATE_VERSION : $baseline)
        && (int) Application::VERSION === (int) getenv('ES_TEST_LARAVEL')
        && $app->providerIsLoaded(EsQueryBuilderServiceProvider::class)
        && ($phase !== 'fresh' || config('cache.serializable_classes') === false)
        && !InstalledVersions::isInstalled('orchestra/testbench')
        && (new ReflectionClass(QueryBuilder::class))->getFileName() ===
            __DIR__ . '/vendor/lowell/laravel-es-query-builder/src/Query/QueryBuilder.php'
        && config()->has('elasticsearch.query_builder.cursor_max_requests') === $newConfig
        && ($phase === 'fresh' || config('es-fields.host_catalog.rank.type') === 'integer')
        && config('elasticsearch.query_builder.cache_ttl') === 137
        && config('elasticsearch.query_builder.cache_enabled') === true
        && config('elasticsearch.query_builder.skip_bootstrap') === false
        && config('elasticsearch.write.refresh') === true && $app['cache']->store()->getStore() instanceof FileStore,
        'Unexpected package, published configuration or file cache.');
    $docs = $app->make(DocumentManager::class);
    $create = in_array($phase, ['stable', 'fresh'], true);
    if ($create) {
        createFixture($indices, $index, $file);
    }
    checkOwner($indices, $index, $file);
    if ($create) {
        foreach (['a' => 1, 'b' => 2, 'c' => 2, 'd' => 0] as $id => $rank) {
            $docs->create($index, $id, [
                'rank' => $rank, 'ordinal' => ORDINALS[$id], 'sku' => $id, 'state' => $id === 'd' ? 'hidden' : 'visible',
                'sort' => "business-$id", 'meta' => ['label' => "label-$id"],
            ]);
        }
    }

    // 独立于包的结果缓存格式，证明切换版本时保留了同一个宿主 FileStore。
    $marker = 'esqb_probe:' . $index;
    $previous = cache()->get($marker);
    verify(match ($phase) {
        'stable', 'fresh' => $previous === null,
        'preview' => $previous === 'stable',
        'candidate' => $previous === 'preview',
        'rollback' => $previous === 'candidate',
    }, 'Host cache was cleared or phases ran out of order.');
    $builder = $app->make(QueryBuilder::class);
    verify($builder->getCurrentIndex() === $index, 'Incorrect default index.');
    checkProjection($builder, $modern);
    $uint64Exact = checkOrdinals($builder->newQuery(), $modern);
    $ids = $phase === 'rollback' ? ['c', 'a', 'b'] : ['a', 'b', 'c'];
    $queries = queryMatrix($app, $index);
    if ($phase === 'preview' && $baseline === '2.0.0') {
        // v2.0.0 预热的第 8 版投影缓存不得交付给新版消费者。
        $searches = $observer->searches;
        $hits = $observer->getHits;
        verify($queries[1][0]->get()->pluck('_id')->all() === $ids
            && $observer->searches === $searches + 1 && $observer->getHits === $hits,
            'Candidate reused a result produced by the old projection policy.');
    }
    foreach ($queries as [$query, $cache]) {
        checkReads($query, $ids, $cache, $observer);
    }

    if ($write) {
        checkOwner($indices, $index, $file);
        $updated = $docs->update($index, 'c', ['rank' => 0], ['include_write_effects' => true]);
        $row = $builder->newQuery()->withIndexMetadata()->findUnique('c', ['rank']);
        verify(($updated['write_effects']['applied'] ?? null) === 1
            && ($row['_index'] ?? null) === $index && ($row['rank'] ?? null) === 0 && !isset($row['state']),
            'Candidate write effects or unique lookup failed.');
        $ids = ['c', 'a', 'b'];
        // 更新前构造的查询与从容器重新解析的查询都必须读取新顺序。
        foreach ([$queries, queryMatrix($app, $index)] as $matrix) {
            foreach ($matrix as [$query, $cache]) {
                checkReads($query, $ids, $cache, $observer);
            }
        }
    }
    [$exportQuery] = $queries[array_key_last($queries)];
    $pit = $modern ? $exportQuery->pitIterator(2, strict: true) : $exportQuery->pitIterator(2);
    $export = iterator_to_array($pit, false);
    verify(array_column($export, '_id') === $ids && array_column($export, 'code') === $ids,
        'PIT omitted, duplicated or reordered documents.');
    $cleaned = in_array($phase, ['rollback', 'fresh'], true);
    if ($cleaned) {
        cleanup($indices, $index, $file);
    } else {
        verify(cache()->put($marker, $phase, 3600), 'Could not save the host cache marker.');
    }
    return $result + compact('newConfig', 'previous', 'ids', 'uint64Exact', 'cleaned') + [
        'strictPit' => $modern, 'combinations' => count($queries), 'telemetry' => $observer,
    ];
}

try {
    verify((($argc === 3 && $argv[1] === 'cleanup') || ($argc === 4 && (
        ($argv[1] === 'fresh' && $argv[3] === 'fresh')
        || (in_array($argv[1], ['stable', 'preview', 'candidate', 'rollback'], true) && isset(RELEASE_COMMITS[$argv[3]]))
    ))) && preg_match('/^[a-f0-9]{16}$/D', $argv[2]) === 1,
        'Usage: php compatibility.php <phase> <16 lowercase hex digits> [baseline version|fresh]');
    echo json_encode(runProbe($argv[1], $argv[2], $argv[3] ?? null), JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
