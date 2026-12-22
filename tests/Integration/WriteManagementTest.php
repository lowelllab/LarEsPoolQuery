<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\ByQueryException;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Throwable;

class WriteManagementTest extends TestCase
{
    private IndexManager $indices;
    private AliasManager $aliases;
    private DocumentManager $documents;
    private BulkManager $bulk;
    private string $prefix;
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing');
        }

        $this->indices = $this->app->make(IndexManager::class);
        $this->aliases = $this->app->make(AliasManager::class);
        $this->documents = $this->app->make(DocumentManager::class);
        $this->bulk = $this->app->make(BulkManager::class);
        $this->prefix = 'lowell_esqb_test_write_' . bin2hex(random_bytes(7));
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->created as $index) {
                $client = $this->app->make(IndexClientInterface::class);
                if ($client->indexExists(['index' => $index])) {
                    $client->deleteIndex(['index' => $index]);
                }
            }
        } finally {
            QueryBuilder::clearMappingCache();
            parent::tearDown();
        }
    }

    private function createIndex(string $suffix = 'v1', array $extra = []): string
    {
        $index = $this->prefix . '_' . $suffix;
        $this->indices->create($index, $extra + [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'sku' => ['type' => 'keyword'],
                'price' => ['type' => 'integer'],
                'active' => ['type' => 'boolean'],
            ]],
        ]);
        $this->created[] = $index;
        return $index;
    }

    private function assertHttpError(int $status, callable $request): void
    {
        try {
            $request();
        } catch (Throwable $error) {
            $this->assertSame($status, $error->getCode(), $error->getMessage());
            return;
        }
        $this->fail("Expected HTTP {$status}.");
    }

    public function test_document_lifecycle_and_optimistic_concurrency(): void
    {
        $index = $this->createIndex();
        $docs = $this->documents;
        $this->assertFalse($docs->exists($index, 0));
        $created = $docs->create($index, 0, ['sku' => 'A', 'price' => 1], ['refresh' => 'wait_for']);
        $this->assertSame('created', $created['result']);
        $this->assertTrue($docs->exists($index, 0));
        $this->assertHttpError(409, fn () => $docs->create($index, 0, ['price' => 2]));

        $token = ['if_seq_no' => $created['_seq_no'], 'if_primary_term' => $created['_primary_term']];
        $this->assertSame('updated', $docs->update($index, 0, ['price' => 3], $token)['result']);
        $this->assertHttpError(409, fn () => $docs->delete($index, 0, $token));
        $this->assertSame(['sku' => 'A', 'price' => 3], $docs->get($index, 0)['_source']);

        $this->assertSame('updated', $docs->index($index, 0, ['price' => 4])['result']);
        $this->assertSame(['price' => 4], $docs->get($index, 0)['_source']);
        $generated = $docs->index($index, null, ['sku' => 'auto']);
        $this->assertTrue($docs->exists($index, $generated['_id']));
        $this->assertSame('created', $docs->upsert($index, 'u', ['sku' => 'U'])['result']);
        $this->assertSame('updated', $docs->upsert($index, 'u', ['price' => 7])['result']);
        $this->assertSame('U', $docs->get($index, 'u')['_source']['sku']);
        $this->assertSame('deleted', $docs->delete($index, 0, ['refresh' => true])['result']);
        $this->assertFalse($docs->exists($index, 0));
        $this->assertHttpError(404, fn () => $docs->delete($index, 0));
        $this->assertHttpError(404, fn () => $docs->update($index, 0, ['price' => 8]));
    }

    public function test_chunked_bulk_preserves_partial_failures_and_invalidates_cached_hits(): void
    {
        $index = $this->createIndex();
        $query = new QueryBuilder($this->app->make(EsClientInterface::class), $index);
        $query->withCache()->cacheFullResult()->take(20);
        $this->assertCount(0, $query->get());
        $operations = [
            ['action' => 'create', 'id' => 1, 'document' => ['sku' => 'A']],
            ['action' => 'index', 'id' => 2, 'document' => ['sku' => 'B']],
            ['action' => 'create', 'id' => 1, 'document' => ['sku' => 'duplicate']],
            ['action' => 'update', 'id' => 1, 'document' => ['price' => 5]],
            ['action' => 'delete', 'id' => 2],
            ['action' => 'upsert', 'id' => 3, 'document' => ['sku' => 'C']],
            ['action' => 'index', 'document' => ['sku' => 'auto']],
        ];
        $result = $this->bulk->execute($index, $operations, ['refresh' => true], 2);
        $this->assertTrue($result['errors']);
        $this->assertSame(6, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(409, $result['items'][2]['create']['status']);
        $this->assertNotEmpty($result['items'][2]['create']['error']['type']);
        $this->assertSame('A', $this->documents->get($index, 1)['_source']['sku']);
        $this->assertSame(5, $this->documents->get($index, 1)['_source']['price']);
        $this->assertFalse($this->documents->exists($index, 2));
        $this->assertSame(['A', 'C', 'auto'], $query->get()->pluck('sku')->sort()->values()->all());

        $result = $this->bulk->deleteMany($index, [1, 2, 3], ['refresh' => true]);
        $this->assertSame(2, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(404, $result['items'][1]['delete']['status']);
        $this->assertSame(['auto'], $query->get()->pluck('sku')->all());
    }

    public function test_streaming_batches_use_the_write_alias_and_stop_when_iteration_stops(): void
    {
        $alias = $this->prefix . '_write';
        $index = $this->createIndex(extra: ['aliases' => [$alias => ['is_write_index' => true]]]);
        $operations = (static function () {
            foreach ([1, 2, 3] as $id) {
                yield ['action' => 'index', 'id' => $id, 'document' => ['sku' => "stream-{$id}"]];
            }
        })();
        $batches = $this->bulk->executeBatches($alias, $operations, ['require_alias' => true], 2);
        $this->assertFalse($this->documents->exists($index, 1));
        $first = $batches->current();
        $this->assertSame(2, $first['succeeded']);
        $this->assertSame($index, $first['items'][0]['index']['_index']);
        $this->assertTrue($this->documents->exists($index, 2));
        $this->assertFalse($this->documents->exists($index, 3));
        $batches->next();
        $this->assertSame(1, $batches->current()['succeeded']);
        $this->assertSame('stream-3', $this->documents->get($index, 3)['_source']['sku']);
    }

    public function test_update_and_delete_by_query_only_affect_selected_documents(): void
    {
        $index = $this->createIndex();
        $result = $this->bulk->indexMany($index, [
            ['id' => 1, 'document' => ['sku' => 'A', 'price' => 1]],
            ['id' => 2, 'document' => ['sku' => 'B', 'price' => 2]],
        ], ['refresh' => true]);
        $this->assertSame(2, $result['succeeded']);
        $filter = ['term' => ['sku' => 'A']];
        $updated = $this->documents->updateByQuery($index, ['bool' => [
            'filter' => ['range' => ['price' => ['gte' => 0]]],
            'should' => [$filter],
            'minimum_should_match' => 1,
        ]], ['price' => 7], ['refresh' => true]);
        $this->assertSame(1, $updated['updated']);
        $this->assertSame(7, $this->documents->get($index, 1)['_source']['price']);
        $deleted = $this->documents->deleteByQuery($index, ['bool' => ['filter' => [$filter]]], [
            'refresh' => true, 'max_docs' => 1,
        ]);
        $this->assertSame(1, $deleted['deleted']);
        $this->assertFalse($this->documents->exists($index, 1));
        $this->assertSame(2, $this->documents->get($index, 2)['_source']['price']);
    }

    public function test_null_minimum_cannot_widen_update_or_delete_scope(): void
    {
        $index = $this->createIndex();
        $this->bulk->indexMany($index, [
            ['id' => 1, 'document' => ['sku' => 'A', 'price' => 1]],
            ['id' => 2, 'document' => ['sku' => 'B', 'price' => 1]],
        ], ['refresh' => true]);
        $query = ['bool' => [
            'filter' => ['term' => ['price' => 1]],
            'should' => [['term' => ['sku' => 'A']]],
            'minimum_should_match' => null,
        ]];
        foreach ([
            fn () => $this->documents->updateByQuery($index, $query, ['price' => 3]),
            fn () => $this->documents->deleteByQuery($index, $query),
        ] as $write) {
            try {
                $write();
                $this->fail('An ambiguous write must be rejected.');
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString('minimum_should_match', $error->getMessage());
            }
        }
        foreach ([1, 2] as $id) {
            $this->assertSame(1, $this->documents->get($index, $id)['_source']['price']);
        }

        $query['bool']['minimum_should_match'] = '2<-25% 9<-3';
        $this->assertSame(1, $this->documents->deleteByQuery($index, $query, ['refresh' => true])['deleted']);
        $this->assertFalse($this->documents->exists($index, 1));
        $this->assertTrue($this->documents->exists($index, 2));
    }

    public function test_by_query_http_failure_exposes_partial_progress_across_mixed_mappings(): void
    {
        $alias = $this->prefix . '_mixed';
        $integer = $this->createIndex();
        $keyword = $this->createIndex('v2', ['mappings' => ['properties' => [
            'sku' => ['type' => 'keyword'],
            'price' => ['type' => 'keyword'],
        ]]]);
        foreach ([$integer, $keyword] as $index) {
            $this->aliases->add($alias, $index);
            $this->documents->index($index, 1, ['sku' => 'A', 'price' => 1], ['refresh' => true]);
        }
        $cached = (new QueryBuilder($this->app->make(EsClientInterface::class), $keyword))->withCache();
        $this->assertSame(1, $cached->get()->first()['price']);
        try {
            $this->documents->updateByQuery(
                $alias,
                ['term' => ['sku' => 'A']],
                ['price' => 'unavailable'],
                ['refresh' => true],
            );
            $this->fail('The integer mapping must reject the invalid value.');
        } catch (ByQueryException $error) {
            $this->assertSame(400, $error->getCode());
            $this->assertSame(400, $error->getPrevious()?->getCode());
            $this->assertSame(1, $error->response['updated']);
            $this->assertCount(1, $error->response['failures']);
            $this->assertSame($integer, $error->response['failures'][0]['index']);
        }
        $this->assertSame(1, $this->documents->get($integer, 1)['_source']['price']);
        $this->assertSame('unavailable', $this->documents->get($keyword, 1)['_source']['price']);
        $this->assertSame('unavailable', $cached->get()->first()['price']);
    }

    public function test_delete_by_query_reports_committed_deletes_on_a_blocked_index_failure(): void
    {
        $alias = $this->prefix . '_deletions';
        $blocked = $this->createIndex('blocked');
        $writable = $this->createIndex('writable');
        foreach ([$blocked, $writable] as $index) {
            $this->aliases->add($alias, $index);
            $this->documents->index($index, 1, ['sku' => 'A'], ['refresh' => true]);
        }
        $this->indices->putSettings($blocked, ['index.blocks.write' => true]);
        $cached = (new QueryBuilder($this->app->make(EsClientInterface::class), $alias))->withCache();
        $this->assertSame(2, $cached->paginate(5, 1)->total());
        try {
            $this->documents->deleteByQuery($alias, ['term' => ['sku' => 'A']], ['refresh' => true]);
            $this->fail('The blocked index must reject the delete.');
        } catch (ByQueryException $error) {
            $this->assertSame(403, $error->getCode());
            $this->assertSame(403, $error->getPrevious()?->getCode());
            $this->assertSame(1, $error->response['deleted']);
            $this->assertCount(1, $error->response['failures']);
            $this->assertSame($blocked, $error->response['failures'][0]['index']);
        }
        $this->assertTrue($this->documents->exists($blocked, 1));
        $this->assertFalse($this->documents->exists($writable, 1));
        $this->assertSame(1, $cached->paginate(5, 1)->total());
    }

    public function test_manage_mapping_settings_and_delete_only_the_physical_index(): void
    {
        $alias = $this->prefix . '_live';
        $index = $this->createIndex(extra: ['aliases' => [$alias => []]]);
        $this->assertTrue($this->indices->exists($index));
        $this->assertArrayHasKey($index, $this->indices->get($index));
        $this->assertTrue($this->aliases->exists($alias, $index));
        $this->indices->putMapping($index, ['properties' => ['tag' => ['type' => 'keyword']]]);
        $this->assertSame('keyword', $this->indices->getMapping($index)[$index]['mappings']['properties']['tag']['type']);
        $this->indices->putSettings($index, ['refresh_interval' => '5s']);
        $this->assertSame('5s', $this->indices->getSettings($index)[$index]['settings']['index']['refresh_interval']);
        $this->assertSame(0, $this->indices->refresh($index)['_shards']['failed']);
        try {
            $this->indices->delete($alias);
            $this->fail('A physical index is required for deletion.');
        } catch (InvalidArgumentException) {
            $this->assertTrue($this->indices->exists($index));
        }
        $this->indices->delete($index);
        $this->assertFalse($this->indices->exists($index));
        $this->assertFalse($this->aliases->exists($alias));
    }

    public function test_data_stream_cannot_be_updated_as_a_physical_index_before_or_after_rollover(): void
    {
        $stream = $this->prefix . '_stream';
        $alias = $this->prefix . '_view';
        $api = $this->app->make(EsClientInterface::class)->raw()->indices();
        $api->putIndexTemplate(['name' => $stream, 'body' => [
            'index_patterns' => [$stream . '*'],
            'data_stream' => new \stdClass(),
            'template' => ['settings' => [
                'number_of_shards' => 1, 'number_of_replicas' => 0, 'refresh_interval' => '5s',
            ]],
        ]]);
        try {
            $api->createDataStream(['name' => $stream]);
            try {
                $this->assertStreamUnchanged($stream, 1);
                $this->aliases->add($alias, $stream);
                $this->assertTrue($this->aliases->exists($alias));
                $this->assertStreamUnchanged($stream, 1);
                $api->rollover(['alias' => $stream]);
                $this->assertStreamUnchanged($stream, 2);
            } finally {
                $api->deleteDataStream(['name' => $stream]);
            }
        } finally {
            $api->deleteIndexTemplate(['name' => $stream]);
        }
    }

    private function assertStreamUnchanged(string $stream, int $expectedIndices): void
    {
        foreach ([
            fn () => $this->indices->putMapping($stream, ['properties' => ['tag' => ['type' => 'keyword']]]),
            fn () => $this->indices->putSettings($stream, ['refresh_interval' => '23s']),
        ] as $mutate) {
            try {
                $mutate();
                $this->fail('A data stream cannot be used as a physical index.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('physical index', $e->getMessage());
            }
        }
        $backing = $this->indices->get($stream);
        $this->assertCount($expectedIndices, $backing);
        foreach ($backing as $index) {
            $this->assertArrayNotHasKey('tag', $index['mappings']['properties'] ?? []);
            $this->assertSame('5s', $index['settings']['index']['refresh_interval']);
        }
    }

    public function test_alias_switch_preserves_filter_and_invalidates_both_query_entries(): void
    {
        $alias = $this->prefix . '_live';
        $old = $this->createIndex();
        $next = $this->createIndex('v2');
        $this->assertSame([], $this->aliases->indexesFor($alias));
        $this->aliases->add($alias, $old, [
            'filter' => ['term' => ['active' => true]], 'is_write_index' => true,
        ]);
        $client = $this->app->make(EsClientInterface::class);
        $cached = (new EsQueryBuilderIntegrated($client, $alias))->withCache()->orderBy('sku');
        $physical = (new QueryBuilder($client, $old))->withCache()->take(10);
        $this->assertCount(0, $cached->paginate(10, 1)->items());
        $this->assertCount(0, $physical->get());

        $this->documents->index($old, 1, ['sku' => 'old', 'active' => true], ['refresh' => true]);
        $this->assertSame('old', $cached->paginate(10, 1)->items()[0]['sku']);
        $this->documents->index($alias, 2, ['sku' => 'hidden', 'active' => false], [
            'refresh' => true, 'require_alias' => true,
        ]);
        $this->assertCount(2, $physical->get());
        $this->assertSame(1, $cached->paginate(10, 1)->total());
        $deleted = $this->documents->deleteByQuery($alias, ['term' => ['sku' => 'old']], ['refresh' => true]);
        $this->assertSame(1, $deleted['deleted']);
        $this->assertSame(['hidden'], $physical->get()->pluck('sku')->all());
        $this->assertSame(0, $cached->paginate(10, 1)->total());

        $this->documents->create($next, 3, ['sku' => 'next', 'active' => true], ['refresh' => true]);
        $this->aliases->switchTo($alias, $next);
        $this->assertSame([$next], $this->aliases->indexesFor($alias));
        $this->assertTrue($this->aliases->get($alias)[$next]['aliases'][$alias]['is_write_index']);
        $this->assertSame('next', $cached->paginate(10, 1)->items()[0]['sku']);
        $this->documents->create($next, 5, ['sku' => 'second', 'active' => true], ['refresh' => true]);
        $this->assertSame(2, $cached->paginate(10, 1)->total());
        $this->documents->create($alias, 4, ['sku' => 'inactive', 'active' => false], ['refresh' => true]);
        $this->assertSame(2, $cached->count());
        $this->aliases->remove($alias, $next);
        $this->assertFalse($this->aliases->exists($alias));
        $this->assertTrue($this->indices->exists($old));
        $this->assertTrue($this->indices->exists($next));
    }

    public function test_alias_with_multiple_sources_routes_writes_and_can_be_consolidated(): void
    {
        $alias = $this->prefix . '_all';
        $old = $this->createIndex();
        $next = $this->createIndex('v2');
        $this->aliases->update([
            ['add' => ['alias' => $alias, 'index' => $old, 'is_write_index' => false]],
            ['add' => ['alias' => $alias, 'index' => $next, 'is_write_index' => true]],
        ]);
        $this->assertSame([$old, $next], $this->aliases->indexesFor($alias));
        $this->documents->index($old, 1, ['sku' => 'old'], ['refresh' => true]);
        $this->documents->index($alias, 2, ['sku' => 'new'], ['require_alias' => true, 'refresh' => true]);
        $this->assertFalse($this->documents->exists($old, 2));
        $this->assertTrue($this->documents->exists($next, 2));
        $query = (new QueryBuilder($this->app->make(EsClientInterface::class), $alias))->withCache()->take(10);
        $this->assertCount(2, $query->get());
        $this->aliases->switchTo($alias, $next, ['is_write_index' => true]);
        $this->assertSame([$next], $this->aliases->indexesFor($alias));
        $this->assertSame(['new'], $query->get()->pluck('sku')->all());
        $this->assertTrue($this->documents->exists($old, 1));
    }
}
