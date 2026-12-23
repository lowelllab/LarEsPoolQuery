<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class WriteVisibilityTest extends TestCase
{
    public function test_laravel_searchable_writes_wait_for_visibility_and_by_query_uses_boolean_refresh(): void
    {
        config(['elasticsearch.write' => ['visibility' => 'searchable']]);
        $client = $this->createMock(DocumentClientInterface::class);
        $this->app->instance(DocumentClientInterface::class, $client);
        $docs = $this->app->make(DocumentManager::class);
        $client->expects($this->once())->method('get')->with(['index' => 'products', 'id' => '1'])->willReturn([]);
        foreach (['create' => 1, 'index' => 1, 'update' => 2, 'delete' => 1] as $method => $times) {
            $result = match ($method) { 'create' => 'created', 'delete' => 'deleted', default => 'updated' };
            $client->expects($this->exactly($times))->method($method)
                ->with($this->callback(fn ($params) => $params['refresh'] === 'wait_for'))
                ->willReturn(['result' => $result, '_index' => 'products']);
        }
        foreach (['updateByQuery' => 'updated', 'deleteByQuery' => 'deleted'] as $method => $counter) {
            $client->expects($this->once())->method($method)
                ->with($this->callback(fn ($params) => $params['refresh'] === true))
                ->willReturn([$counter => 1, 'timed_out' => false, 'failures' => []]);
        }

        $doc = ['price' => 1];
        $docs->get('products', 1);
        $docs->create('products', 1, $doc);
        $docs->index('products', null, $doc);
        $docs->update('products', 1, $doc);
        $docs->upsert('products', 1, $doc);
        $docs->delete('products', 1);
        $docs->updateByQuery('products', ['term' => $doc], ['price' => 2]);
        $docs->deleteByQuery('products', ['term' => $doc]);
    }

    public function test_searchable_bulk_invalidates_after_each_response_before_yielding(): void
    {
        config(['elasticsearch.write' => ['visibility' => 'searchable']]);
        $this->seedIndexVersions('products');
        $client = $this->createMock(DocumentClientInterface::class);
        $this->app->instance(DocumentClientInterface::class, $client);
        $bulk = $this->app->make(BulkManager::class);
        $submitted = 0;
        $client->expects($this->exactly(2))->method('bulk')
            ->willReturnCallback(function (array $params) use (&$submitted): array {
                $this->assertSame('wait_for', $params['refresh']);
                $this->assertSame($submitted, Cache::get('es_index_cache_version:products'));
                ++$submitted;
                return [
                    'errors' => false, 'took' => 1,
                    'items' => [['delete' => ['_index' => 'products', '_id' => (string) $submitted, 'status' => 200]]],
                ];
            });
        $ops = [['action' => 'delete', 'id' => 1], ['action' => 'delete', 'id' => 2]];
        foreach ($bulk->executeBatches('products', $ops, chunkSize: 1) as $batch) {
            $this->assertSame(1, $batch['succeeded']);
            $this->assertSame($submitted, Cache::get('es_index_cache_version:products'));
        }
    }

    public function test_configured_true_and_per_call_overrides_remain_available_when_searchable(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $docs = new DocumentManager($client, defaultRefresh: 'true', visibility: 'searchable');
        $refresh = [];
        $client->expects($this->exactly(2))->method('delete')
            ->willReturnCallback(static function (array $params) use (&$refresh): array {
                $refresh[] = $params['refresh'];
                return ['result' => 'deleted', '_index' => 'products'];
            });
        $docs->delete('products', 1);
        $docs->delete('products', 2, ['refresh' => 'wait_for']);
        $this->assertSame([true, 'wait_for'], $refresh);

        $client->expects($this->once())->method('bulk')
            ->with($this->callback(fn ($params) => $params['refresh'] === true))
            ->willReturn([
                'errors' => false, 'took' => 1,
                'items' => [['delete' => ['_index' => 'products', '_id' => '3', 'status' => 200]]],
            ]);
        (new BulkManager($client, visibility: 'searchable'))->deleteMany('products', [3], ['refresh' => true]);
    }

    public function test_previously_published_config_without_visibility_preserves_eventual_behavior(): void
    {
        config(['elasticsearch.write' => ['refresh' => 'wait_for']]);
        $client = $this->createMock(DocumentClientInterface::class);
        $this->app->instance(DocumentClientInterface::class, $client);
        $client->expects($this->once())->method('delete')
            ->with(['index' => 'products', 'id' => '1', 'refresh' => false])
            ->willReturn(['result' => 'deleted', '_index' => 'products']);
        $this->app->make(DocumentManager::class)->delete('products', 1, ['refresh' => false]);
    }

    #[TestWith(['index', false])]
    #[TestWith(['index', 'false'])]
    #[TestWith(['bulk', 'false'])]
    #[TestWith(['deleteByQuery', false])]
    #[TestWith(['deleteByQuery', 'wait_for'])]
    public function test_single_call_cannot_downgrade_visibility(string $method, bool|string $refresh): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method($method);
        $docs = new DocumentManager($client, visibility: 'searchable');
        $bulk = new BulkManager($client, visibility: 'searchable');
        $options = ['refresh' => $refresh];
        $this->expectException(InvalidArgumentException::class);
        match ($method) {
            'index' => $docs->index('products', 1, ['price' => 1], $options),
            'bulk' => $bulk->deleteMany('products', [1], $options),
            'deleteByQuery' => $docs->deleteByQuery('products', ['term' => ['price' => 1]], $options),
        };
    }

    #[TestWith([DocumentManager::class, ['visibility' => 'search']])]
    #[TestWith([DocumentManager::class, ['visibility' => 'searchable', 'refresh' => false]])]
    #[TestWith([DocumentManager::class, ['visibility' => 'searchable', 'by_query_refresh' => 'false']])]
    #[TestWith([DocumentManager::class, ['visibility' => 'searchable', 'by_query_refresh' => 'wait_for']])]
    #[TestWith([BulkManager::class, ['visibility' => 'searchable', 'refresh' => 'false']])]
    public function test_conflicting_settings_are_rejected_at_construction(string $manager, array $settings): void
    {
        config(['elasticsearch.write' => $settings]);
        $this->app->instance(DocumentClientInterface::class, $this->createStub(DocumentClientInterface::class));
        $this->expectException(InvalidArgumentException::class);
        $this->app->make($manager);
    }

    public function test_lost_response_still_invalidates_without_replaying_the_write(): void
    {
        $this->seedIndexVersions('products');
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('index')
            ->with($this->callback(fn ($params) => $params['refresh'] === 'wait_for'))
            ->willThrowException(new RuntimeException('lost response'));
        try {
            (new DocumentManager($client, visibility: 'searchable'))->index('products', null, ['price' => 1]);
            $this->fail('A lost response cannot be acknowledged.');
        } catch (RuntimeException $error) {
            $this->assertSame('lost response', $error->getMessage());
            $this->assertSame(1, Cache::get('es_index_cache_version:products'));
        }
    }
}
