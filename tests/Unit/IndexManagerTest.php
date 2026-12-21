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
        $client->expects($this->exactly(3))->method('getAlias')->with(['index' => 'products'])->willReturn([
            'products' => ['aliases' => ['catalog' => [], 'writer' => ['is_write_index' => true]]],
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
        $client->expects($this->never())->method('deleteIndex');
        $this->expectException(InvalidArgumentException::class);
        (new IndexManager($client))->delete($expression);
    }

    public function test_delete_does_not_resolve_an_alias_into_a_physical_index(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('getAlias')->willReturn(['products_v1' => ['aliases' => ['products' => []]]]);
        $client->expects($this->never())->method('deleteIndex');
        $this->expectException(InvalidArgumentException::class);
        (new IndexManager($client))->delete('products');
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
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('createIndex')->willReturn($response);
        $this->expectException(RuntimeException::class);
        (new IndexManager($client))->create('products');
    }

    public function test_refresh_surfaces_failed_shards(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('refreshIndex')->willReturn(['_shards' => ['failed' => 1]]);
        $this->expectException(RuntimeException::class);
        (new IndexManager($client))->refresh('products');
    }
}
