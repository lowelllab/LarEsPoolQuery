<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;

final class ImplicitIndexCacheTest extends TestCase
{
    private array $hits = [];

    #[TestWith(['upsert'])]
    #[TestWith(['bulk_upsert'])]
    #[TestWith(['bulk_rejected'])]
    public function test_template_alias_tracks_implicitly_created_physical_indices(string $operation): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $aliases = $this->app->make(AliasManager::class);
        $docs = $this->app->make(DocumentManager::class);
        $bulk = $this->app->make(BulkManager::class);
        Telemetry::register($client, ['observer' => function (array $event): void {
            if ($event['outcome'] === 'hit') {
                $this->hits[] = $event['operation'];
            }
        }]);

        $prefix = 'lowell_esqb_test_implicit_' . bin2hex(random_bytes(7));
        $first = $prefix . '_v1';
        $next = $prefix . '_v2';
        $alias = $prefix . '_read';
        $api = $client->raw()->indices();
        $api->putIndexTemplate(['name' => $prefix, 'body' => [
            'index_patterns' => [$prefix . '_v*'],
            'template' => [
                'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
                'mappings' => ['dynamic' => 'strict', 'properties' => ['rank' => ['type' => 'integer']]],
                'aliases' => [$alias => new stdClass()],
            ],
        ]]);
        try {
            $indices->create($first);
            $docs->create($first, 1, ['rank' => 1], ['refresh' => true]);
            $this->assertSame([$first], $aliases->indexesFor($alias));
            $this->assertFalse($indices->exists($next));

            // 同时覆盖构造时已知的别名和 buildParams 最后改写的实际请求目标。
            $rewritten = new class($client, $first, $alias) extends QueryBuilder {
                public function __construct(EsClientInterface $client, string $index, private string $readAlias)
                {
                    parent::__construct($client, $index);
                }

                protected function buildParams(bool $count = false): array
                {
                    $params = parent::buildParams($count);
                    $params['index'] = $this->readAlias;
                    return $params;
                }
            };
            $readers = [new QueryBuilder($client, $alias), $rewritten];
            foreach ($readers as $query) {
                $query->withCache()->cacheFullResult()->orderBy('rank')->take(10);
            }
            $this->assertCachedRanks($readers, [1]);

            if ($operation === 'upsert') {
                $result = $docs->upsert($next, 2, ['rank' => 2], ['refresh' => true]);
                $this->assertSame('created', $result['result']);
            } elseif ($operation === 'bulk_upsert') {
                $result = $bulk->upsertMany($next, [
                    ['id' => 2, 'document' => ['rank' => 2]],
                ], ['refresh' => true]);
                $this->assertSame(1, $result['succeeded']);
            } else {
                $result = $bulk->indexMany($next, [
                    ['id' => 2, 'document' => ['unknown' => 2]],
                ], ['refresh' => true]);
                $this->assertSame(1, $result['failed']);
                $this->assertSame(400, $result['items'][0]['index']['status']);
            }
            $this->assertSame([$first, $next], $aliases->indexesFor($alias));
            if ($operation === 'bulk_rejected') {
                // 严格映射拒绝了文档，但模板已扩展别名。重新缓存时也必须依赖这个空索引。
                $this->assertCachedRanks($readers, [1]);
                // 绕开管理器补齐测试数据，确保只有后续物理索引 update 能触发失效。
                $client->raw()->index(['index' => $next, 'id' => '2', 'body' => ['rank' => 2], 'refresh' => true]);
            } else {
                $this->assertCachedRanks($readers, [1, 2]);
            }
            $docs->update($next, 2, ['rank' => 0], ['refresh' => true]);
            $this->assertCachedRanks($readers, [0, 1]);
        } finally {
            try {
                foreach ([$next, $first] as $index) {
                    if ($indices->exists($index)) {
                        $indices->delete($index);
                    }
                }
            } finally {
                $api->deleteIndexTemplate(['name' => $prefix]);
            }
        }
    }

    /** @param list<QueryBuilder> $readers */
    private function assertCachedRanks(array $readers, array $expected): void
    {
        foreach ($readers as $query) {
            $this->hits = [];
            for ($i = 0; $i < 2; ++$i) {
                $this->assertSame($expected, $query->get()->pluck('rank')->all());
                $page = $query->paginate(10, 1);
                $this->assertSame(count($expected), $page->total());
                $this->assertSame($expected, array_column($page->items(), 'rank'));
            }
            $this->assertSame(['cache.get', 'cache.paginate'], $this->hits);
        }
    }
}
