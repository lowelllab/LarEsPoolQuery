<?php

declare(strict_types=1);

/**
 * 分页探针：from/size paginate + search_after（索引 lowell_esqb_e2e_product）。
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/load-env.php';

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider;
use Orchestra\Testbench\Foundation\Application as TestbenchApplication;

$app = TestbenchApplication::create(
    dirname(__DIR__) . '/vendor/orchestra/testbench-core/laravel',
    null,
    [
        'extra' => [
            'providers' => [EsQueryBuilderServiceProvider::class],
        ],
    ]
);
$app['config']->set('elasticsearch.query_builder.cache_enabled', false);
$app['config']->set('cache.default', 'array');

$index = getenv('ES_DEFAULT_INDEX') ?: 'lowell_esqb_e2e_product';
$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => false,
]);

function qb($client, string $index): EsQueryBuilderIntegrated
{
    EsQueryBuilderIntegrated::clearMappingCache($index);
    return new EsQueryBuilderIntegrated($client, $index, [
        'cache_enabled' => false,
        'log_queries' => false,
        'throw_exceptions' => true,
    ]);
}

function ids($items): array
{
    return collect($items)->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
}

$ok = true;

echo "========== A) from/size paginate (perPage=4) ==========\n";
$total = (int) qb($client, $index)->whereNull('deleted_at', 'filter')->count();
$perPage = 4;
$maxPage = (int) max(1, (int) ceil($total / $perPage));
echo "total={$total} maxPage={$maxPage}\n";

$allIds = [];
for ($page = 1; $page <= $maxPage; $page++) {
    $p = qb($client, $index)
        ->whereNull('deleted_at', 'filter')
        ->orderBy('id', 'asc')
        ->paginate($perPage, $page);
    $pageIds = ids($p->items());
    $allIds = array_merge($allIds, $pageIds);
    echo sprintf(
        "page=%d currentPage=%d count=%d ids=[%s] last_sort=%s\n",
        $page,
        $p->currentPage(),
        count($pageIds),
        implode(',', $pageIds),
        json_encode($p->last_sort ?? null)
    );
}

// 请求窗口仍在 max_result_window 内，但超过实际末页时保留页码并返回空页。
$overflow = qb($client, $index)->whereNull('deleted_at', 'filter')->orderBy('id', 'asc')->paginate($perPage, $maxPage + 5);
echo sprintf(
    "overflow page=%d currentPage=%d ids=[%s]\n",
    $maxPage + 5,
    $overflow->currentPage(),
    implode(',', ids($overflow->items()))
);
$ok = $ok && $overflow->currentPage() === $maxPage + 5 && !$overflow->items();

$unique = array_values(array_unique($allIds));
sort($unique);
$fromOk = count($allIds) === count($unique) && count($unique) === $total;
echo sprintf(
    "from/size: fetched=%d unique=%d no_dup=%s covers_all=%s\n",
    count($allIds),
    count($unique),
    count($allIds) === count($unique) ? 'YES' : 'NO',
    $fromOk ? 'YES' : 'NO'
);
$ok = $ok && $fromOk;

echo "\n========== B) paginate → search_after ==========\n";
$page1 = qb($client, $index)->whereNull('deleted_at', 'filter')->orderBy('id', 'asc')->paginate(4, 1);
$page2 = qb($client, $index)->whereNull('deleted_at', 'filter')->orderBy('id', 'asc')
    ->searchAfter($page1->last_sort)->take(4)->get();
$id1 = ids($page1->items());
$id2 = ids($page2);
echo "page1 ids=[", implode(',', $id1), "] last_sort=", json_encode($page1->last_sort), "\n";
echo "page2 ids=[", implode(',', $id2), "]\n";

$noOverlap = empty(array_intersect($id1, $id2));
$contiguous = !empty($id2) && max($id1) < min($id2);
echo 'no_overlap=', $noOverlap ? 'YES' : 'NO', ' contiguous_asc=', $contiguous ? 'YES' : 'NO', "\n";
$ok = $ok && $noOverlap && $contiguous;

$sort2 = $page2->last()['_sort'] ?? null;
if ($sort2) {
    $page3 = qb($client, $index)->whereNull('deleted_at', 'filter')->orderBy('id', 'asc')
        ->searchAfter($sort2)->take(4)->get();
    $id3 = ids($page3);
    echo "page3 ids=[", implode(',', $id3), "]\n";
    $ok = $ok && empty(array_intersect($id2, $id3)) && empty(array_intersect($id1, $id3));
}

echo "\n========== C) search_after without take (expect throw) ==========\n";
try {
    qb($client, $index)->orderBy('id', 'asc')->searchAfter([1])->get();
    echo "FAIL: expected InvalidArgumentException\n";
    $ok = false;
} catch (InvalidArgumentException $e) {
    echo 'OK: ', $e->getMessage(), "\n";
}

echo "\n========== D) cursorPaginate ==========\n";
$cursorIds = [];
do {
    $cursor = qb($client, $index)->whereNull('deleted_at', 'filter')->orderBy('id')->cursorPaginate($perPage);
    array_push($cursorIds, ...ids($cursor->items()));
    $ok = $ok && $cursor->previousPageUrl() === null;
    if ($url = $cursor->nextPageUrl()) {
        parse_str(parse_url($url, PHP_URL_QUERY), $args);
        request()->replace($args);
    }
} while ($url && $cursor->currentPage() < $maxPage);
$ok = $ok && !$url && $cursorIds === $allIds;
echo 'cursor ids=[', implode(',', $cursorIds), "]\n";

echo "\n========== RESULT ==========\n";
echo $ok ? "PASS\n" : "FAIL\n";
exit($ok ? 0 : 1);
