<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use LogicException;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\ByQueryException;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\RequestState;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class DocumentManagerTest extends TestCase
{
    #[TestWith([['result' => 'created'], false])]
    #[TestWith([['result' => 'deleted', 'timed_out' => true], true])]
    #[TestWith([['result' => 'deleted', 'status' => 503], false])]
    #[TestWith([['result' => 'deleted', 'error' => ['type' => 'unexpected']], true])]
    public function test_uncertain_delete_is_not_acknowledged_or_replayed_and_invalidates_both_names(
        array $response, bool $collect,
    ): void {
        $this->seedIndexVersions('live', 'physical');
        $response += ['_index' => 'physical', '_id' => '1'];
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('delete')->willReturn($response);
        try {
            (new DocumentManager($client))->delete('live', 1, ['include_write_effects' => $collect]);
            $this->fail('Uncertain delete was acknowledged.');
        } catch (UnexpectedValueException $e) {
            $this->assertStringContainsString('Unconfirmed', $e->getMessage());
        }
        foreach (['live', 'physical'] as $name) {
            $this->assertSame(1, Cache::get("es_index_cache_version:{$name}"));
        }
        $state = new RequestState(0);
        $bulk = ['errors' => false, 'took' => 1, 'items' => [['delete' => $response + ['status' => 200]]]];
        foreach ([$state->event('delete', 0, $response, null), $state->event('bulk', 0, $bulk, null)] as $event) {
            $this->assertFalse($event['write_confirmed']);
            $this->assertSame(1, $event['write_effects']['unknown']);
            $this->assertSame(0, $event['write_effects']['applied']);
        }
    }

    public function test_read_only_custom_clients_are_still_supported_and_write_capabilities_are_lazy(): void
    {
        $this->app->instance(EsClientInterface::class, new FakeEsClient());
        $this->assertSame(0, $this->app->make(QueryBuilder::class)->count());
        foreach ([DocumentClientInterface::class, IndexClientInterface::class] as $contract) {
            try {
                $this->app->make($contract);
                $this->fail('A read-only client has no write capabilities.');
            } catch (LogicException $e) {
                $this->assertStringContainsString($contract, $e->getMessage());
            }
        }
        $this->app->instance(DocumentClientInterface::class, $this->createStub(DocumentClientInterface::class));
        $this->app->instance(IndexClientInterface::class, $this->createStub(IndexClientInterface::class));
        foreach ([DocumentManager::class, BulkManager::class, IndexManager::class, AliasManager::class] as $manager) {
            $this->assertInstanceOf($manager, $this->app->make($manager));
        }
    }

    public function test_document_requests_keep_the_requested_index_id_options_and_metadata(): void
    {
        $this->seedIndexVersions('live', 'physical');
        $client = $this->createMock(DocumentClientInterface::class);
        $manager = new DocumentManager($client);
        $target = ['index' => 'live', 'id' => '0', 'routing' => 'customer'];
        $document = ['sku' => 'X'];
        $response = ['_index' => 'physical', '_id' => '0', '_version' => 1, 'result' => 'created'];
        $client->expects($this->once())->method('create')->with($target + ['body' => $document])->willReturn($response);
        $client->expects($this->once())->method('get')->with($target)->willReturn(['_source' => $document]);
        $client->expects($this->once())->method('exists')->with($target)->willReturn(true);
        $client->expects($this->once())->method('delete')->with($target + ['refresh' => 'wait_for'])
            ->willReturn(['result' => 'deleted', '_index' => 'physical']);
        $this->assertSame($response, $manager->create('live', 0, $document, ['routing' => 'customer']));
        $this->assertTrue($manager->exists('live', '0', ['routing' => 'customer']));
        $this->assertSame($document, $manager->get('live', 0, ['routing' => 'customer'])['_source']);
        $manager->delete('live', 0, ['routing' => 'customer', 'refresh' => 'wait_for']);
        foreach (['live', 'physical'] as $name) {
            $this->assertSame(2, Cache::get("es_index_cache_version:{$name}"));
        }
    }

    public function test_merge_and_upsert_do_not_replace_a_document(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $bodies = [];
        $client->expects($this->exactly(2))->method('update')->willReturnCallback(function (array $params) use (&$bodies) {
            $bodies[] = $params['body'];
            return ['result' => 'updated', '_index' => 'catalog'];
        });
        $changes = ['stock' => 2];
        $manager = new DocumentManager($client);
        $manager->update('catalog', 'a', $changes);
        $manager->upsert('catalog', 'b', $changes);
        $this->assertSame([['doc' => $changes], ['doc' => $changes, 'doc_as_upsert' => true]], $bodies);
    }

    public function test_single_write_effects_use_the_wire_action_and_never_add_a_read(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('exists');
        $client->expects($this->never())->method('get');
        $target = ['index' => 'catalog', 'id' => '1'];
        $patch = ['doc' => ['qty' => 1], 'doc_as_upsert' => true];
        $client->expects($this->once())->method('update')->with($target + ['body' => $patch])
            ->willReturn(['_index' => 'catalog', 'result' => 'noop']);
        $deleted = ['_index' => 'catalog', 'result' => 'deleted'];
        $client->expects($this->once())->method('delete')->with($target)->willReturn($deleted);
        $manager = new DocumentManager($client);
        $result = $manager->upsert('catalog', 1, ['qty' => 1], ['include_write_effects' => 'true']);
        $this->assertSame(1, $result['write_effects']['noop_by_action']['update']);
        $this->assertSame(0, $result['write_effects']['applied']);
        $this->assertSame($deleted, $manager->delete('catalog', 1, ['include_write_effects' => 'false']));
    }

    #[TestWith([''])]
    #[TestWith([' '])]
    #[TestWith(['*'])]
    #[TestWith(['_all'])]
    #[TestWith(['one,two'])]
    #[TestWith(['prod?'])]
    #[TestWith(['prod%2A'])]
    #[TestWith(['one/other'])]
    #[TestWith(['remote:prod'])]
    public function test_ambiguous_targets_are_rejected_before_deleting(string $name): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('delete');
        $this->expectException(InvalidArgumentException::class);
        (new DocumentManager($client))->delete($name, 1);
    }

    #[TestWith([['index' => 'other']])]
    #[TestWith([['body' => ['match_all' => []]]])]
    #[TestWith([['id' => 9]])]
    #[TestWith([['refresh' => 'yes']])]
    #[TestWith([['include_write_effects' => null]])]
    #[TestWith([['include_write_effects' => 'yes']])]
    #[TestWith([['max_bytes' => 1024]])]
    #[TestWith([['if_seq_no' => 0]])]
    #[TestWith([['if_primary_term' => 1]])]
    #[TestWith([['if_primary_term' => 1, 'if_seq_no' => -1]])]
    public function test_unsafe_options_are_rejected_before_writing(array $options): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('index');
        $this->expectException(InvalidArgumentException::class);
        (new DocumentManager($client))->index('catalog', 1, ['stock' => 1], $options);
    }

    #[TestWith([[]])]
    #[TestWith([['match_all' => ['boost' => 1]]])]
    #[TestWith([['bool' => ['must' => [], 'filter' => []]]])]
    #[TestWith([['bool' => ['must_not' => [['term' => ['id' => 1]]]]]])]
    #[TestWith([['bool' => ['should' => [['match_all' => []]]]]])]
    #[TestWith([['bool' => ['filter' => ['term' => ['active' => true]], 'should' => [['term' => ['id' => 2]]]]]])]
    #[TestWith([['bool' => ['must' => ['term' => ['id' => 1]], 'must_not' => ['match_all' => []]]]])]
    #[TestWith([['prefix' => ['sku' => '']]])]
    #[TestWith([['prefix' => ['sku' => ['value' => '']]]])]
    #[TestWith([['range' => ['price' => []]]])]
    #[TestWith([['range' => ['price' => ['gte' => null]]]])]
    #[TestWith([['match' => ['name' => ['query' => 'a', 'zero_terms_query' => 'all']]]])]
    #[TestWith([['match_phrase' => ['name' => ['query' => '', 'zero_terms_query' => 'all']]]])]
    #[TestWith([['term' => ['price' => 1]], ['q' => '*']])]
    #[TestWith([['term' => ['price' => 1]], ['wait_for_completion' => false]])]
    #[TestWith([['term' => ['price' => 1]], ['max_docs' => 0]])]
    #[TestWith([['term' => ['price' => 1]], ['refresh' => 'wait_for']])]
    public function test_by_query_rejects_unscoped_or_overridden_requests(array $query, array $options = []): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('deleteByQuery');
        $this->expectException(InvalidArgumentException::class);
        (new DocumentManager($client))->deleteByQuery('products', $query, $options);
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([" \t"])]
    #[TestWith([false])]
    #[TestWith([1.0])]
    #[TestWith([[]])]
    #[TestWith(['not a number'])]
    #[TestWith(['1.5'])]
    #[TestWith(['101%'])]
    #[TestWith(['-101%'])]
    #[TestWith(['2147483648'])]
    #[TestWith(['2<'])]
    #[TestWith(['2<-25% 1<-3'])]
    #[TestWith(['2<-25% 9<bad'])]
    public function test_invalid_minimum_is_rejected_even_inside_a_nested_write(mixed $minimum): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('deleteByQuery');
        $filter = ['bool' => [
            'must' => [['term' => ['items.active' => true]]],
            'should' => [['term' => ['items.id' => 1]]],
            'minimum_should_match' => $minimum,
        ]];
        $query = ['nested' => ['path' => 'items', 'query' => ['bool' => ['filter' => $filter]]]];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum_should_match');
        (new DocumentManager($client))->deleteByQuery('products', $query);
    }

    public function test_invalid_match_minimum_does_not_reach_update_by_query(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('updateByQuery');
        $query = ['match' => ['name' => ['query' => 'blue chair', 'minimum_should_match' => null]]];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum_should_match');
        (new DocumentManager($client))->updateByQuery('products', $query, ['active' => false]);
    }

    #[TestWith([0])]
    #[TestWith(['0'])]
    #[TestWith([-1])]
    #[TestWith(['-25%'])]
    #[TestWith(['75%'])]
    #[TestWith(['3<90%'])]
    #[TestWith(['3 < 90%'])]
    #[TestWith(['2<-25% 9<-3'])]
    public function test_explicit_write_minimum_is_passed_through(int|string $minimum): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $query = ['bool' => [
            'filter' => ['term' => ['tenant' => 'A']],
            'should' => [['term' => ['active' => true]]],
            'minimum_should_match' => $minimum,
        ]];
        $client->expects($this->once())->method('updateByQuery')
            ->with($this->callback(fn (array $params) => $params['body']['query'] === $query))
            ->willReturn(['updated' => 1, 'timed_out' => false, 'failures' => []]);
        (new DocumentManager($client))->updateByQuery('products', $query, ['price' => 2]);
    }

    public function test_update_by_query_keeps_values_out_of_the_script_and_reports_partial_failure(): void
    {
        $this->seedIndexVersions('products');
        $client = $this->createMock(DocumentClientInterface::class);
        $changes = ['name' => "O'Brien", 'stock' => 0];
        $response = ['updated' => 3, 'timed_out' => false, 'failures' => [['status' => 409]]];
        $client->expects($this->once())->method('updateByQuery')
            ->with($this->callback(function (array $params) use ($changes): bool {
                $script = $params['body']['script'];
                $this->assertSame($changes, $script['params']['changes']);
                $this->assertStringNotContainsString($changes['name'], $script['source']);
                return true;
            }))->willReturn($response);
        try {
            (new DocumentManager($client))->updateByQuery('products', ['term' => ['sku' => 'A']], $changes);
            $this->fail('Partial failures must be reported.');
        } catch (ByQueryException $e) {
            $this->assertSame($response, $e->response);
            $this->assertSame(1, Cache::get('es_index_cache_version:products'));
        }
    }

    public function test_metadata_permissions_do_not_mask_a_lost_document_response(): void
    {
        $this->seedIndexVersions('catalog');
        $client = $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
        $failure = new RuntimeException('lost response');
        $client->expects($this->once())->method('create')->willThrowException($failure);
        $client->expects($this->once())->method('getAlias')->willThrowException(new RuntimeException('forbidden', 403));
        try {
            (new DocumentManager($client))->create('catalog', 1, ['stock' => 3]);
            $this->fail('A lost response must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame($failure, $e);
            $this->assertSame(1, Cache::get('es_index_cache_version:catalog'));
        }
    }

    public function test_version_conflict_does_not_invalidate_cache_or_hide_the_error(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $failure = new RuntimeException('version conflict', 409);
        $client->expects($this->once())->method('create')->willThrowException($failure);
        try {
            (new DocumentManager($client))->create('catalog', 1, ['stock' => 3]);
            $this->fail('A rejected write must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame($failure, $e);
            $this->assertFalse(Cache::has('es_index_cache_version:catalog'));
        }
    }
}
