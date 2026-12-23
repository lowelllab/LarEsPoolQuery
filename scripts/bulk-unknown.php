<?php

declare(strict_types=1);

use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Symfony\Component\Process\Process;

/** 只在 ES 已确认并刷新后替换单项响应。禁止测试代理重放请求或代替管理器失效缓存。 */
function writeUnknownBulk(DocumentClientInterface&IndexClientInterface $client, string $prefix, string $mode): void
{
    [$action, $id, $strict, $report] = match ($mode) {
        'bulk-update' => ['update', 1, false, true],
        'bulk-delete' => ['delete', 2, false, false],
        'bulk-strict-update' => ['update', 3, true, false],
        'bulk-strict-delete' => ['delete', 4, true, true],
    };
    $index = "{$prefix}_bulk";
    $proxy = Mockery::mock(DocumentClientInterface::class, IndexClientInterface::class);
    $proxy->allows('getIndex')->andReturnUsing($client->getIndex(...));
    $proxy->allows('getAlias')->andReturnUsing($client->getAlias(...));
    $proxy->expects('bulk')->once()->andReturnUsing(static function (array $params) use (
        $client, $action, $id, $index, $mode,
    ): array {
        $result = $client->bulk($params);
        $item = $result['items'][0][$action];
        verifyWrite(!$result['errors'] && count($result['items']) === 1 && $item['_index'] === $index
            && $item['_id'] === (string) $id && $item['result'] === $action . 'd', "Unexpected ES result for {$mode}.");
        $result['errors'] = true;
        $result['items'][0][$action] = [
            '_index' => $index, '_id' => (string) $id, 'status' => 503,
            'error' => ['type' => 'unavailable_shards_exception', 'reason' => 'Injected after commit'],
        ];
        return $result;
    });
    $bulk = new BulkManager($proxy, defaultRefresh: true);
    $target = $strict ? $index : "{$index}_write";
    $options = ['require_physical_index' => $strict, 'include_write_effects' => $report];
    $result = $action === 'delete'
        ? $bulk->deleteMany($target, [$id], $options)
        : $bulk->updateMany($target, [['id' => $id, 'document' => ['rank' => $id + 4]]], $options);
    Mockery::close();
    verifyWrite($result['errors'] && $result['failed'] === 1 && $result['succeeded'] === 0,
        "Unexpected failure counts for {$mode}.");
    if ($report) {
        verifyWrite($result['failed_offsets'] === [0] && $result['write_effects']['unknown'] === 1
            && $result['write_effects']['applied'] === 0, "Unexpected write effects for {$mode}.");
    }
}

/**
 * @param callable(string): Process $start
 * @param callable(Process): void $join
 * @param callable(QueryBuilder, list<string>): void $check
 */
function checkUnknownBulk(
    EsClientInterface&IndexClientInterface&DocumentClientInterface $client,
    string $prefix,
    callable $start,
    callable $join,
    callable $check,
): void {
    $index = "{$prefix}_bulk";
    $indices = new IndexManager($client);
    $indices->create($index, [
        'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
        'aliases' => ["{$index}_write" => ['is_write_index' => true], "{$index}_read" => new stdClass()],
    ]);
    try {
        $rows = array_map(static fn (int $id) => ['id' => $id, 'document' => ['rank' => $id]], [1, 2, 3, 4]);
        $seed = (new BulkManager($client))->createMany($index, $rows, ['refresh' => true]);
        verifyWrite($seed['succeeded'] === 4, 'Incomplete bulk fixtures.');
        $readers = [
            (new QueryBuilder($client, $index))->orderBy('rank'),
            (new QueryBuilder($client, "{$index}_write"))->orderBy('rank'),
            (new QueryBuilder($client, "{$index}_read"))->orderBy('rank'),
            // 不解析物理来源时，只能依靠读别名自身或拓扑版本失效。
            (new QueryBuilder($client, "{$index}_read", ['skip_bootstrap' => true]))->orderBy('rank'),
        ];
        foreach ($readers as $reader) {
            $check($reader, ['1', '2', '3', '4']);
        }
        // 每次独立写一项，避免同批成功项或读进程本地失效掩盖旧缓存。
        foreach ([
            'bulk-update' => ['2', '3', '4', '1'],
            'bulk-delete' => ['3', '4', '1'],
            'bulk-strict-update' => ['4', '1', '3'],
            'bulk-strict-delete' => ['1', '3'],
        ] as $mode => $expected) {
            $join($start($mode));
            foreach ($readers as $reader) {
                $check($reader, $expected);
            }
            echo "{$mode} injected 503 after commit, physical and alias reads OK\n";
        }
    } finally {
        $indices->delete($index);
    }
}
