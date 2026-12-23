<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class WriteRefreshTest extends TestCase
{
    public function test_laravel_binds_refresh_to_writes_only_and_accepts_per_request_overrides(): void
    {
        config(['elasticsearch.write.refresh' => 'wait_for', 'elasticsearch.write.by_query_refresh' => 'true']);
        $client = $this->createMock(DocumentClientInterface::class);
        $this->app->instance(DocumentClientInterface::class, $client);
        $docs = $this->app->make(DocumentManager::class);
        $target = ['index' => 'live', 'id' => '1'];
        $client->expects($this->once())->method('get')->with($target)->willReturn(['_id' => '1']);
        $client->expects($this->once())->method('exists')->with($target)->willReturn(true);
        $refresh = [];
        foreach (['create' => 1, 'index' => 1, 'update' => 2, 'delete' => 1] as $method => $times) {
            $client->expects($this->exactly($times))->method($method)
                ->willReturnCallback(static function (array $params) use (&$refresh, $method): array {
                    $refresh[] = $params['refresh'];
                    $result = match ($method) { 'create' => 'created', 'delete' => 'deleted', default => 'updated' };
                    return ['result' => $result, '_index' => 'v1'];
                });
        }
        $body = ['stock' => 1];
        $docs->create('live', 1, $body);
        $docs->get('live', 1);
        $docs->exists('live', 1);
        $docs->index('live', null, $body);
        $docs->update('live', 1, $body, ['refresh' => false]);
        $docs->upsert('live', 1, $body);
        $docs->delete('live', 1);
        $this->assertSame(['wait_for', 'wait_for', false, 'wait_for', 'wait_for'], $refresh);

        $client->expects($this->once())->method('updateByQuery')
            ->with($this->callback(fn ($params) => $params['refresh'] === true))
            ->willReturn(['updated' => 1, 'timed_out' => false, 'failures' => []]);
        $client->expects($this->once())->method('deleteByQuery')
            ->with($this->callback(fn ($params) => $params['refresh'] === false))
            ->willReturn(['deleted' => 1, 'timed_out' => false, 'failures' => []]);
        $query = ['term' => $body];
        $docs->updateByQuery('live', $query, $body);
        $docs->deleteByQuery('live', $query, ['refresh' => 'false']);
    }

    public function test_bulk_applies_config_to_each_batch_unless_overridden(): void
    {
        config(['elasticsearch.write.refresh' => 'false']);
        $client = $this->createMock(DocumentClientInterface::class);
        $this->app->instance(DocumentClientInterface::class, $client);
        $bulk = $this->app->make(BulkManager::class);
        $refresh = [];
        $client->expects($this->exactly(3))->method('bulk')
            ->willReturnCallback(static function (array $params) use (&$refresh): array {
                $refresh[] = $params['refresh'];
                return [
                    'errors' => false, 'took' => 1,
                    'items' => [['delete' => ['_index' => 'v1', '_id' => '1', 'status' => 200]]],
                ];
            });
        $bulk->deleteMany('live', [1, 2], chunkSize: 1);
        $bulk->deleteMany('live', [3], ['refresh' => 'wait_for']);
        $this->assertSame([false, false, 'wait_for'], $refresh);
    }

    public function test_by_query_does_not_inherit_document_refresh(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('deleteByQuery')
            ->with($this->callback(fn ($params) => !array_key_exists('refresh', $params)))
            ->willReturn(['deleted' => 1, 'timed_out' => false, 'failures' => []]);
        (new DocumentManager($client, 'wait_for'))->deleteByQuery('live', ['term' => ['sku' => 'a']]);
    }

    #[TestWith(['index'])]
    #[TestWith(['bulk'])]
    #[TestWith(['deleteByQuery'])]
    public function test_invalid_defaults_fail_before_io(string $method): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method($method);
        $this->expectException(InvalidArgumentException::class);
        match ($method) {
            'index' => (new DocumentManager($client, 'yes'))->index('live', 1, ['stock' => 1]),
            'bulk' => (new BulkManager($client, 'wait'))->deleteMany('live', [1]),
            'deleteByQuery' => (new DocumentManager($client, defaultByQueryRefresh: 'wait_for'))
                ->deleteByQuery('live', ['term' => ['stock' => 1]]),
        };
    }

    #[TestWith([['_shards' => ['failed' => 0]], true])]
    #[TestWith([['_shards' => ['failed' => 1]], false])]
    #[TestWith([['_shards' => ['failed' => 0], 'timed_out' => true], false])]
    public function test_refresh_invalidates_resolved_indices_and_aliases_even_on_partial_failure(
        array $response,
        bool $success,
    ): void {
        $this->seedIndexVersions('live', 'v1', 'v2', 'reader');
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->once())->method('refreshIndex')->with(['index' => 'live'])->willReturn($response);
        $client->expects($this->exactly(2))->method('getAlias')->with(['index' => 'live'])->willReturn(
            [
                'v1' => ['aliases' => ['live' => [], 'reader' => []]],
                'v2' => ['aliases' => ['live' => []]],
            ],
            ['v2' => ['aliases' => ['live' => []]]],
        );
        try {
            (new IndexManager($client))->refresh('live');
            $this->assertTrue($success);
        } catch (RuntimeException) {
            $this->assertFalse($success);
        }
        foreach (['live', 'v1', 'v2', 'reader'] as $name) {
            $this->assertSame(1, Cache::get("es_index_cache_version:{$name}"));
        }
    }

    public function test_truncated_bulk_response_invalidates_the_actual_write_index(): void
    {
        $this->seedIndexVersions('live', 'v1');
        $client = $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
        $client->expects($this->once())->method('bulk')->willReturn(['items' => []]);
        $client->expects($this->once())->method('getAlias')->with(['index' => 'live'])
            ->willReturn(['v1' => ['aliases' => ['live' => []]]]);
        try {
            (new BulkManager($client, true))->deleteMany('live', [1]);
            $this->fail('A truncated bulk response must not report success.');
        } catch (UnexpectedValueException) {
            $this->assertSame(1, Cache::get('es_index_cache_version:live'));
            $this->assertSame(1, Cache::get('es_index_cache_version:v1'));
        }
    }
}
