<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;

final class ImplicitIndexInvalidationTest extends TestCase
{
    private function client(): MockObject&DocumentClientInterface&IndexClientInterface
    {
        return $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
    }

    private function seedVersions(string ...$names): void
    {
        foreach ([...$names, 'unrelated', WriteCacheInvalidator::TOPOLOGY] as $name) {
            Cache::forever(QueryCacheManager::indexKey($name), 0);
            Cache::forever(QueryCacheManager::mappingKey($name), 0);
        }
    }

    private function assertVersions(string $name, int $result, int $mapping): void
    {
        $this->assertSame($result, Cache::get(QueryCacheManager::indexKey($name)), $name);
        $this->assertSame($mapping, Cache::get(QueryCacheManager::mappingKey($name)), $name);
    }

    public function test_bulk_deduplicates_physical_names_and_aliases_in_a_single_request(): void
    {
        $this->seedVersions('incoming', 'logs-1', '42', 'view', 'archive');
        $client = $this->client();
        $items = $operations = [];
        foreach (['logs-1', 'logs-1', '42', '42'] as $id => $index) {
            $items[] = ['index' => ['_index' => $index, '_id' => $id, 'status' => 201]];
            $operations[] = ['id' => $id, 'document' => ['rank' => $id]];
        }
        $client->expects($this->once())->method('bulk')->willReturn(['errors' => false, 'took' => 1, 'items' => $items]);
        $client->expects($this->once())->method('getAlias')->with(['index' => 'logs-1,42'])->willReturn([
            'logs-1' => ['aliases' => ['view' => []]],
            '42' => ['aliases' => ['view' => [], 'archive' => []]],
        ]);
        $result = (new BulkManager($client))->indexMany('incoming', $operations);
        $this->assertSame(4, $result['succeeded']);
        foreach (['incoming', 'logs-1', '42', 'view', 'archive'] as $name) {
            $this->assertVersions($name, 1, 1);
        }
        $this->assertVersions('unrelated', 0, 0);
        $this->assertVersions(WriteCacheInvalidator::TOPOLOGY, 0, 0);
    }

    #[TestWith(['denied'])]
    #[TestWith(['renamed'])]
    #[TestWith(['missing'])]
    #[TestWith(['malformed'])]
    public function test_unresolved_template_aliases_expire_the_shared_generation_without_replay(string $case): void
    {
        $this->seedVersions('input', 'logs-2');
        $client = $this->client();
        $response = ['_index' => 'logs-2', 'result' => 'created'];
        $client->expects($this->once())->method('create')->willReturn($response);
        $alias = $client->expects($this->once())->method('getAlias')->with(['index' => 'logs-2']);
        if ($case === 'denied') {
            $alias->willThrowException(new RuntimeException('forbidden', 403));
        } else {
            $alias->willReturn(match ($case) {
                'renamed' => ['different' => ['aliases' => ['logs-2' => []]]],
                'missing' => [],
                'malformed' => ['logs-2' => ['aliases' => ['logs' => false]]],
            });
        }
        $this->assertSame($response, (new DocumentManager($client))->create('input', 1, ['rank' => 1]));
        $this->assertVersions('input', 1, 1);
        $this->assertVersions('logs-2', 1, 1);
        $this->assertVersions(WriteCacheInvalidator::TOPOLOGY, 1, 0);
    }

    public function test_existing_documents_and_verified_bulk_need_no_additional_metadata_read(): void
    {
        $this->seedVersions('logs', 'view');
        $client = $this->client();
        $client->expects($this->never())->method('getAlias');
        $client->expects($this->once())->method('index')->willReturn(['_index' => 'logs', 'result' => 'updated']);
        (new DocumentManager($client))->index('logs', 1, ['rank' => 1]);
        $client->expects($this->once())->method('getIndex')->willReturn([
            'logs' => ['settings' => ['index' => ['uuid' => 'v1']], 'aliases' => ['view' => []]],
        ]);
        $client->expects($this->exactly(2))->method('bulk')->willReturn(
            ['errors' => false, 'took' => 1, 'items' => [['update' => ['status' => 200, '_index' => 'logs', '_id' => '1']]]],
            ['errors' => false, 'took' => 1, 'items' => [['index' => ['status' => 201, '_index' => 'logs', '_id' => '2']]]],
        );
        $bulk = new BulkManager($client);
        $bulk->updateMany('logs', [['id' => 1, 'document' => ['rank' => 2]]]);
        $bulk->indexMany('logs', [['id' => 2, 'document' => ['rank' => 3]]], ['require_physical_index' => true]);
        $this->assertVersions('logs', 3, 0);
        $this->assertVersions('view', 1, 0);
        $this->assertVersions(WriteCacheInvalidator::TOPOLOGY, 0, 0);
    }

    public function test_standalone_write_without_repository_needs_no_alias_read(): void
    {
        $client = $this->client();
        $client->expects($this->never())->method('getAlias');
        $client->expects($this->once())->method('index')->willReturn(['_index' => 'logs', 'result' => 'created']);
        $app = Facade::getFacadeApplication();
        try {
            Facade::setFacadeApplication(null);
            (new DocumentManager($client))->index('logs', 1, ['rank' => 1]);
        } finally {
            Facade::setFacadeApplication($app);
        }
    }
}
