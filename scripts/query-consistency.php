<?php

declare(strict_types=1);

use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Symfony\Component\Process\Process;

/** 模拟宿主追加内部脚本。两个投影发给 ES 的请求相同，调用方授权的字段不同。 */
final class ScriptProjectionQuery extends QueryBuilder
{
    protected function buildParams(bool $count = false): array
    {
        $params = parent::buildParams($count);
        if (!$count) {
            $params['body']['script_fields']['total'] = ['script' => ['source' => '2 * 3']];
        }
        return $params;
    }
}

function scriptProjection(EsClientInterface $client, string $index, bool $first, bool $explicit): QueryBuilder
{
    $query = (new ScriptProjectionQuery($client, $index))->orderBy('sku')->withCache()
        ->cacheStrategy('short')->setVersion('projection-' . (int) $first);
    return $explicit ? $query->addScriptField('total', ['source' => '2 * 3']) : $query;
}

function verifyProjection(QueryBuilder $query, bool $explicit): void
{
    $row = $query->get()->first();
    verifyWrite(($row['_id'] ?? null) === '1'
        && ($explicit ? ($row['_fields'] ?? null) === ['total' => [6]] : !array_key_exists('_fields', $row)),
        'Unexpected script projection.');
}

function productsByList(EsClientInterface $client, string $index, string $list): QueryBuilder
{
    $lookup = ['terms' => ['sku' => ['index' => $list, 'id' => '42', 'path' => 'allowed']]];
    return (new QueryBuilder($client, $index))->withCache()->whereDisMax([
        ['bool' => collect(['filter' => [$lookup]])],
    ]);
}

function writeQueryFixtures(
    EsClientInterface&DocumentClientInterface $client,
    string $prefix,
    string $mode,
    int &$hits,
): void {
    $index = "{$prefix}_products";
    $docs = new DocumentManager($client, defaultRefresh: true);
    if ($mode === 'list-update' || $mode === 'query-reader') {
        $list = "{$prefix}_list";
        $expected = $mode === 'list-update' ? ['1'] : ['2'];
        $before = $hits;
        verifyWrite(productsByList($client, $index, $list)->get()->pluck('_id')->all() === $expected
            && $hits === $before + 1, "Unexpected cached lookup for {$mode}.");
        if ($mode === 'list-update') {
            verifyWrite($docs->update($list, 42, ['allowed' => [2]])['result'] === 'updated', 'List update failed.');
            return;
        }
        foreach ([false, true] as $first) {
            verifyProjection(scriptProjection($client, $index, $first, $first), $first);
        }
        return;
    }
    $changes = [$mode => 'Red Fox'];
    $result = match ($mode) {
        'dynamic_update' => $docs->update($index, 1, $changes)['result'],
        'dynamic_index' => $docs->index($index, 1, ['sku' => 1] + $changes)['result'],
        'dynamic_bulk' => (new BulkManager($client, defaultRefresh: true))->updateMany($index, [
            ['id' => 1, 'document' => $changes],
        ])['items'][0]['update']['result'],
    };
    verifyWrite($result === 'updated', "Expected an existing document for {$mode}.");
}

/**
 * @param callable(string): Process $start
 * @param callable(Process): void $join
 * @param callable(QueryBuilder, list<string>): void $check
 */
function checkQueryConsistency(
    EsClientInterface&IndexClientInterface&DocumentClientInterface $client,
    Repository $cache,
    string $prefix,
    callable $start,
    callable $join,
    callable $check,
    int &$hits,
): void {
    $index = "{$prefix}_products";
    $alias = "{$index}_read";
    $mixed = "{$index}_mixed";
    $list = "{$prefix}_list";
    $settings = ['number_of_shards' => 1, 'number_of_replicas' => 0];
    $indices = new IndexManager($client);
    $docs = new DocumentManager($client, defaultRefresh: true);
    $created = [];
    try {
        $indices->create($index, [
            'settings' => $settings, 'aliases' => [$alias => new stdClass(), $mixed => new stdClass()],
            'mappings' => ['properties' => ['sku' => ['type' => 'integer']]],
        ]);
        $created[] = $index;
        $docs->create($index, 1, ['sku' => 1]);
        $docs->create($index, 2, ['sku' => 2]);
        $indices->create($list, [
            'settings' => $settings, 'aliases' => [$mixed => new stdClass()],
            'mappings' => ['properties' => ['allowed' => ['type' => 'integer'], 'dynamic_bulk' => ['type' => 'keyword']]],
        ]);
        $created[] = $list;
        $docs->create($list, 42, ['allowed' => [1]]);

        // 防止全局失效掩盖按需 Mapping 检查或外部查询依赖缺失。
        $versions = static fn (string $target): array => QueryCacheManager::versions([
            QueryCacheManager::indexKey($target), QueryCacheManager::mappingKey($target),
            QueryCacheManager::indexKey(WriteCacheInvalidator::TOPOLOGY),
        ], $cache);
        $before = $versions($list);
        // 多索引别名起初只有一个来源映射了该字段，另一个来源将在 Bulk 更新时动态添加 text。
        $partial = (new QueryBuilder($client, $mixed))->where('dynamic_bulk', 'like', 'Red F%');
        verifyWrite($partial->get()->isEmpty(), 'Unexpected initial multi-index alias data.');
        foreach (['dynamic_update', 'dynamic_index', 'dynamic_bulk'] as $field) {
            $readers = [];
            foreach ([$index, $alias] as $target) {
                $readers[$target] = new QueryBuilder($client, $target, ['cache_enabled' => false]);
                $warm = $readers[$target]->newQuery()->where($field, 'like', 'Red F%');
                verifyWrite(!str_contains($warm->toDslJson(), $field . '.keyword') && $warm->get()->isEmpty(),
                    "Unexpected initial mapping on {$target} for {$field}.");
            }
            $join($start($field));
            verifyWrite($versions($list) === $before, "{$field} invalidated unrelated data.");
            foreach ($readers as $target => $reader) {
                // 先禁用结果缓存，确保旧构建器在首次字段推断时已看到新 Mapping。
                $direct = $reader->newQuery()->where($field, 'like', 'Red F%');
                verifyWrite(str_contains($direct->toDslJson(), $field . '.keyword')
                    && $direct->get()->pluck('_id')->all() === ['1'], "Stale mapping on {$target} for {$field}.");
                $check((new QueryBuilder($client, $target))->where($field, 'like', 'Red F%'), ['1']);
            }
        }
        echo "Dynamic update, same-ID index and bulk update refreshed physical and alias mappings OK\n";
        try {
            $partial->newQuery()->where('dynamic_bulk', 'like', 'Red F%');
            throw new RuntimeException('Missed dynamic mapping conflict on multi-index alias.');
        } catch (InvalidArgumentException $error) {
            verifyWrite(str_contains($error->getMessage(), 'dynamic_bulk'), 'Unexpected mapping error.');
        }
        echo "Dynamic mapping conflict on a previously unmapped alias source OK\n";

        $reader = productsByList($client, $index, $list);
        $check($reader, ['1']);
        $before = $versions($index);
        $join($start('list-update'));
        verifyWrite($versions($index) === $before, 'List update invalidated unrelated data.');
        $check($reader, ['2']);
        $check(productsByList($client, $index, $list), ['2']);
        $join($start('query-reader'));
        echo "Collection terms lookup invalidated across processes OK\n";

        foreach ([false, true] as $first) {
            $same = scriptProjection($client, $index, $first, $first);
            $other = scriptProjection($client, $index, $first, !$first);
            verifyWrite($same->toDslJson() === $other->toDslJson(), 'Script requests should be identical.');
            $before = $hits;
            verifyProjection($same, $first);
            verifyWrite($hits === $before + 1, 'Missed script result warmed by worker.');
            verifyProjection($other, !$first);
            verifyWrite($hits === $before + 1, 'Different projections shared a cache key.');
            verifyProjection($other, !$first);
            verifyWrite($hits === $before + 2, 'Second script projection was not cached.');
            verifyProjection($other->withCache(false), !$first);
        }
        echo "Bidirectional script projection cache isolation OK\n";
    } finally {
        foreach ($created as $name) {
            $indices->delete($name);
        }
    }
}
