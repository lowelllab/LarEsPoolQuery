<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class IndexManagerTest extends TestCase
{
    public function test_create_omits_empty_body_and_serializes_empty_alias_options_as_an_object(): void
    {
        $this->seedIndexVersions('catalog');
        $client = $this->createMock(IndexClientInterface::class);
        $requests = [];
        $client->expects($this->exactly(2))->method('createIndex')->willReturnCallback(
            function (array $params) use (&$requests) {
                $requests[] = $params;
                return ['index' => $params['index'], 'acknowledged' => true, 'shards_acknowledged' => true];
            }
        );
        $manager = new IndexManager($client);
        $manager->create('bare');
        $body = [
            'settings' => ['number_of_replicas' => 0],
            'mappings' => ['properties' => ['sku' => ['type' => 'keyword']]],
            'aliases' => ['catalog' => [], 'writer' => ['is_write_index' => 'true']],
        ];
        $response = $manager->create('products', $body);

        $this->assertSame(['index' => 'bare'], $requests[0]);
        $this->assertSame('products', $response['index']);
        $this->assertSame($body['settings'], $requests[1]['body']['settings']);
        $this->assertSame($body['mappings'], $requests[1]['body']['mappings']);
        $this->assertSame('{"catalog":{},"writer":{"is_write_index":true}}', json_encode($requests[1]['body']['aliases']));
        $this->assertSame(1, Cache::get('es_index_cache_version:catalog'));
    }

    public function test_exact_reads_and_refresh_preserve_native_responses(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $params = ['index' => 'products'];
        $client->expects($this->once())->method('indexExists')->with($params)->willReturn(true);
        $client->expects($this->once())->method('getIndex')->with($params)->willReturn(['products' => []]);
        $client->expects($this->once())->method('getMapping')->with($params)->willReturn(['products' => ['mappings' => []]]);
        $client->expects($this->once())->method('getSettings')->with($params)->willReturn(['products' => ['settings' => []]]);
        $client->expects($this->once())->method('refreshIndex')->with($params)->willReturn(['_shards' => ['failed' => 0]]);
        $manager = new IndexManager($client);
        $this->assertTrue($manager->exists('products'));
        $this->assertSame(['products' => []], $manager->get('products'));
        $this->assertSame(['products' => ['mappings' => []]], $manager->getMapping('products'));
        $this->assertSame(['products' => ['settings' => []]], $manager->getSettings('products'));
        $this->assertNull(Cache::get('es_index_cache_version:products'));
        $this->seedIndexVersions('products');
        $this->assertSame(['_shards' => ['failed' => 0]], $manager->refresh('products'));
        $this->assertSame(1, Cache::get('es_index_cache_version:products'));
    }

    public function test_configuration_and_delete_invalidate_index_and_associated_aliases(): void
    {
        $this->seedIndexVersions('products', 'catalog', 'writer');
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->never())->method('getAlias');
        $client->expects($this->exactly(3))->method('getIndex')->with([
            'index' => 'products', 'filter_path' => '*.settings.index.uuid,*.aliases',
        ])->willReturn([
            'products' => [
                'settings' => ['index' => ['uuid' => 'product-id']],
                'aliases' => ['catalog' => [], 'writer' => ['is_write_index' => true]],
            ],
        ]);
        $mapping = ['properties' => ['stock' => ['type' => 'long']]];
        $settings = ['refresh_interval' => '30s'];
        $ack = ['acknowledged' => true];
        $client->expects($this->once())->method('putMapping')->with(['index' => 'products', 'body' => $mapping])->willReturn($ack);
        $client->expects($this->once())->method('putSettings')->with(['index' => 'products', 'body' => $settings])->willReturn($ack);
        $client->expects($this->once())->method('deleteIndex')->with(['index' => 'products'])->willReturn($ack);

        $reader = new FakeEsClient();
        new QueryBuilder($reader, 'catalog');
        $reader->calls = [];
        $manager = new IndexManager($client);
        $this->assertSame($ack, $manager->putMapping('products', $mapping));
        new QueryBuilder($reader, 'catalog');
        $this->assertSame(['info', 'getMapping'], array_column($reader->calls, 'method'));
        $this->assertSame($ack, $manager->putSettings('products', $settings));
        $this->assertSame($ack, $manager->delete('products'));
        foreach (['products', 'catalog', 'writer'] as $target) {
            $this->assertSame(3, Cache::get('es_index_cache_version:' . $target));
        }
    }

    #[TestWith([''])]
    #[TestWith(['_all'])]
    #[TestWith(['products*'])]
    #[TestWith(['a,b'])]
    #[TestWith(['a%2Cb'])]
    public function test_delete_rejects_index_expressions_before_io(string $expression): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->never())->method('getAlias');
        $client->expects($this->never())->method('getIndex');
        $client->expects($this->never())->method('deleteIndex');
        $this->expectException(InvalidArgumentException::class);
        (new IndexManager($client))->delete($expression);
    }

    #[TestWith(['products_v1'])]
    #[TestWith(['.ds-products-000001'])]
    #[TestWith(['.ds-products-000001', '.ds-products-000002'])]
    public function test_aliases_and_data_streams_are_rejected_before_any_mutation(string ...$names): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        // 数据流带别名时，getAlias 会返回与请求同名的单个对象，即使已经滚动。
        $client->method('getAlias')->willReturn(['products' => ['aliases' => ['catalog' => []]]]);
        $metadata = [];
        foreach ($names as $name) {
            $metadata[$name] = ['settings' => ['index' => ['uuid' => $name . '-uuid']], 'aliases' => []];
        }
        $client->expects($this->exactly(3))->method('getIndex')->willReturn($metadata);
        $client->expects($this->never())->method('putMapping');
        $client->expects($this->never())->method('putSettings');
        $client->expects($this->never())->method('deleteIndex');
        $manager = new IndexManager($client);
        foreach ([
            fn () => $manager->putMapping('products', ['properties' => ['tag' => ['type' => 'keyword']]]),
            fn () => $manager->putSettings('products', ['refresh_interval' => '30s']),
            fn () => $manager->delete('products'),
        ] as $mutate) {
            try {
                $mutate();
                $this->fail('Expected a single physical index.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('physical index', $e->getMessage());
            }
        }
        $this->assertNull(Cache::get('es_index_cache_version:products'));
    }

    #[TestWith([null])]
    #[TestWith([['aliases' => []]])]
    #[TestWith([['settings' => ['index' => ['uuid' => 'ok']]]])]
    #[TestWith([['settings' => ['index' => ['uuid' => '_na_']], 'aliases' => []]])]
    #[TestWith([['settings' => ['index' => ['uuid' => ' ']], 'aliases' => []]])]
    #[TestWith([['settings' => ['index' => ['uuid' => 'ok']], 'aliases' => null]])]
    #[TestWith([['settings' => ['index' => ['uuid' => 'ok']], 'aliases' => ['catalog' => null]]])]
    public function test_incomplete_metadata_cannot_authorize_deletion(?array $info): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->once())->method('getIndex')->willReturn($info === null ? [] : ['products' => $info]);
        $client->expects($this->never())->method('deleteIndex');
        $this->expectException(UnexpectedValueException::class);
        (new IndexManager($client))->delete('products');
    }

    public function test_missing_metadata_permission_propagates_without_modifying_settings(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->once())->method('getIndex')->willThrowException(new RuntimeException('forbidden', 403));
        $client->expects($this->never())->method('putSettings');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(403);
        (new IndexManager($client))->putSettings('products', ['refresh_interval' => '30s']);
    }

    #[TestWith([['aliases' => ['catalog*' => []]]])]
    #[TestWith([['aliases' => ['catalog' => ['index' => 'other']]]])]
    #[TestWith([['index' => 'other']])]
    public function test_create_rejects_unsafe_body(array $body): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->never())->method('createIndex');
        $this->expectException(InvalidArgumentException::class);
        (new IndexManager($client))->create('products', $body);
    }

    #[TestWith([['acknowledged' => false]])]
    #[TestWith([['acknowledged' => true, 'shards_acknowledged' => false]])]
    public function test_unconfirmed_creation_is_not_treated_as_success(array $response): void
    {
        $client = $this->createStub(IndexClientInterface::class);
        $client->method('createIndex')->willReturn($response);
        $this->expectException(RuntimeException::class);
        (new IndexManager($client))->create('products');
    }

    public function test_refresh_surfaces_failed_shards(): void
    {
        $client = $this->createStub(IndexClientInterface::class);
        $client->method('refreshIndex')->willReturn(['_shards' => ['failed' => 1]]);
        $this->expectException(RuntimeException::class);
        (new IndexManager($client))->refresh('products');
    }
}
