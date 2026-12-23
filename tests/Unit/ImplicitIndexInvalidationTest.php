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
use UnexpectedValueException;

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

    public function test_unknown_items_and_creations_share_one_binding_lookup_and_invalidation_per_target(): void
    {
        $this->seedVersions('input', 'logs', '42', 'view', 'other', 'conflict');
        $client = $this->client();
        $items = [
            ['delete' => ['_index' => 'logs', 'status' => 503]],
            ['update' => ['_index' => 'logs', 'status' => 408]],
            ['create' => ['_index' => '42', '_id' => '3', 'status' => 201, 'result' => 'created']],
            ['delete' => ['_index' => '42', 'status' => 200, 'timed_out' => true]],
            ['update' => ['_index' => 'other', '_id' => '5', 'status' => 200, 'result' => 'updated']],
            ['create' => ['_index' => 'conflict', 'status' => 409]],
        ];
        $client->expects($this->once())->method('bulk')->willReturn(['errors' => true, 'took' => 1, 'items' => $items]);
        $client->expects($this->once())->method('getAlias')->with(['index' => 'logs,42'])->willReturn([
            'logs' => ['aliases' => ['view' => []]], '42' => ['aliases' => ['view' => []]],
        ]);
        $document = ['document' => ['n' => 1]];
        $result = (new BulkManager($client))->execute('input', [
            ['action' => 'delete', 'id' => 1],
            ['action' => 'update', 'id' => 2] + $document,
            ['action' => 'create', 'id' => 3] + $document,
            ['action' => 'delete', 'id' => 4],
            ['action' => 'update', 'id' => 5] + $document,
            ['action' => 'create', 'id' => 6] + $document,
        ], ['include_write_effects' => true]);
        $this->assertSame([0, 1, 3, 5], $result['failed_offsets']);
        $this->assertSame(3, $result['write_effects']['unknown']);
        $this->assertSame(1, $result['write_effects']['conflicts']);
        $this->assertSame(2, $result['write_effects']['applied']);
        foreach (['input', 'logs', '42', 'view', 'other'] as $target) {
            $this->assertVersions($target, 1, 1);
        }
        foreach (['conflict', 'unrelated', WriteCacheInvalidator::TOPOLOGY] as $target) {
            $this->assertVersions($target, 0, 0);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_unknown_strict_delete_preserves_preflight_aliases_when_target_or_bindings_are_missing(bool $hasTarget): void
    {
        $this->seedVersions('logs', 'before', 'after');
        $client = $this->client();
        $client->expects($this->once())->method('getIndex')->willReturn([
            'logs' => ['settings' => ['index' => ['uuid' => 'v1']], 'aliases' => ['before' => []]],
        ]);
        $item = ['status' => 503] + ($hasTarget ? ['_index' => 'logs'] : []);
        $client->expects($this->once())->method('bulk')->willReturn([
            'errors' => true, 'took' => 1, 'items' => [['delete' => $item]],
        ]);
        $lookup = $client->expects($this->once())->method('getAlias')->with(['index' => 'logs']);
        if ($hasTarget) {
            $lookup->willThrowException(new RuntimeException('forbidden', 403));
        } else {
            $lookup->willReturn(['logs' => ['aliases' => ['after' => []]]]);
        }
        $result = (new BulkManager($client))->deleteMany('logs', [1], ['require_physical_index' => true]);
        $this->assertSame(1, $result['failed']);
        $this->assertArrayNotHasKey('write_effects', $result);
        $this->assertVersions('logs', 1, 1);
        $this->assertVersions('before', 1, 1);
        $this->assertVersions('after', (int) !$hasTarget, (int) !$hasTarget);
        $this->assertVersions(WriteCacheInvalidator::TOPOLOGY, 1, 0);
    }

    public function test_definite_conflicts_and_missing_deletes_do_not_invalidate_or_read_metadata(): void
    {
        $this->seedVersions('logs');
        $client = $this->client();
        $client->expects($this->never())->method('getAlias');
        $client->expects($this->once())->method('bulk')->willReturn([
            'errors' => true, 'took' => 1, 'items' => [
                ['create' => ['_index' => 'logs', 'status' => 409]],
                ['delete' => ['_index' => 'logs', 'status' => 404, 'result' => 'not_found']],
            ],
        ]);
        $result = (new BulkManager($client))->execute('logs', [
            ['action' => 'create', 'id' => 1, 'document' => ['n' => 1]],
            ['action' => 'delete', 'id' => 2],
        ]);
        $this->assertSame(2, $result['failed']);
        $this->assertVersions('logs', 0, 0);
        $this->assertVersions(WriteCacheInvalidator::TOPOLOGY, 0, 0);
    }

    public function test_success_status_with_an_unknown_effect_keeps_counts_but_invalidates_aliases(): void
    {
        $this->seedVersions('logs', 'view');
        $client = $this->client();
        $client->expects($this->once())->method('bulk')->willReturn([
            'errors' => false, 'took' => 1, 'items' => [
                ['delete' => ['_index' => 'logs', '_id' => '1', 'status' => 200]],
                ['delete' => ['_index' => 'logs', '_id' => '2', 'status' => 200, 'result' => 'updated']],
            ],
        ]);
        $client->expects($this->once())->method('getAlias')->with(['index' => 'logs'])->willReturn([
            'logs' => ['aliases' => ['view' => []]],
        ]);
        $result = (new BulkManager($client))->deleteMany('logs', [1, 2], ['include_write_effects' => true]);
        $this->assertSame(2, $result['succeeded']);
        $this->assertSame(2, $result['write_effects']['unknown']);
        $this->assertVersions('logs', 1, 1);
        $this->assertVersions('view', 1, 1);
        $this->assertVersions(WriteCacheInvalidator::TOPOLOGY, 0, 0);
    }

    public function test_batch_timeout_overrides_item_success_and_stops_subsequent_batches(): void
    {
        $this->seedVersions('input', 'logs', 'view');
        $client = $this->client();
        $client->expects($this->once())->method('bulk')->willReturn([
            'errors' => false, 'took' => 1, 'timed_out' => true, 'items' => [
                ['delete' => ['_index' => 'logs', '_id' => '1', 'status' => 200, 'result' => 'deleted']],
            ],
        ]);
        $client->expects($this->once())->method('getAlias')->with(['index' => 'input'])->willReturn([
            'logs' => ['aliases' => ['view' => []]],
        ]);
        try {
            (new BulkManager($client))->deleteMany('input', [1, 2], chunkSize: 1);
            $this->fail('A timed-out batch cannot be confirmed.');
        } catch (UnexpectedValueException $e) {
            $this->assertStringContainsString('Unconfirmed', $e->getMessage());
        }
        foreach (['input', 'logs', 'view'] as $target) {
            $this->assertVersions($target, 1, 1);
        }
        $this->assertVersions(WriteCacheInvalidator::TOPOLOGY, 1, 0);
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
            ['errors' => false, 'took' => 1, 'items' => [['update' => ['status' => 200, '_index' => 'logs', '_id' => '1', 'result' => 'updated']]]],
            ['errors' => false, 'took' => 1, 'items' => [['index' => ['status' => 201, '_index' => 'logs', '_id' => '2', 'result' => 'created']]]],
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
