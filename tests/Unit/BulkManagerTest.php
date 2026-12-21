<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class BulkManagerTest extends TestCase
{
    public function test_stopping_after_one_batch_neither_reads_nor_writes_a_second_batch(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('bulk')->willReturn([
            'errors' => false, 'took' => 1,
            'items' => [['delete' => ['_index' => 'v1', '_id' => '1', 'status' => 200]]],
        ]);
        $operations = (function () {
            yield ['action' => 'delete', 'id' => 1];
            $this->fail('The next operation must not be read before the consumer resumes iteration.');
        })();

        $batches = (new BulkManager($client))->executeBatches('live', $operations, chunkSize: 1);
        $this->assertFalse(Cache::has('es_index_cache_version:live'));
        $this->seedIndexVersions('live');
        foreach ($batches as $batch) {
            $this->assertSame(1, $batch['succeeded']);
            $this->assertSame(1, Cache::get('es_index_cache_version:live'));
            break;
        }
    }

    public function test_batch_totals_are_independent_after_a_partial_failure(): void
    {
        $first = [
            ['delete' => ['_index' => 'v1', '_id' => '1', 'status' => 200]],
            ['delete' => ['_index' => 'v1', '_id' => '2', 'status' => 403, 'error' => ['type' => 'forbidden']]],
        ];
        $last = [['delete' => ['_index' => 'v1', '_id' => '3', 'status' => 200]]];
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->exactly(2))->method('bulk')->willReturn(
            ['errors' => true, 'took' => 4, 'items' => $first],
            ['errors' => false, 'took' => 2, 'items' => $last],
        );
        $operations = array_map(fn ($id) => ['action' => 'delete', 'id' => $id], [1, 2, 3]);
        $batches = (new BulkManager($client))->executeBatches('v1', $operations, chunkSize: 2);
        $this->assertSame([
            ['errors' => true, 'items' => $first, 'took' => 4, 'succeeded' => 1, 'failed' => 1],
            ['errors' => false, 'items' => $last, 'took' => 2, 'succeeded' => 1, 'failed' => 0],
        ], iterator_to_array($batches));
    }

    public function test_mixed_operations_stream_by_document_and_report_every_result_in_order(): void
    {
        $this->seedIndexVersions('live', 'v1');
        $items = [
            ['index' => ['_index' => 'v1', '_id' => 'generated', 'status' => 201]],
            ['create' => ['_index' => 'v1', '_id' => '1', 'status' => 409, 'error' => ['type' => 'conflict']]],
            ['update' => ['_index' => 'v1', '_id' => '0', 'status' => 200]],
            ['delete' => ['_index' => 'v1', '_id' => '2', 'status' => 404, 'result' => 'not_found']],
            ['update' => ['_index' => 'v1', '_id' => '3', 'status' => 201]],
        ];
        $requests = [];
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->exactly(3))->method('bulk')
            ->willReturnCallback(function (array $params) use (&$requests, $items): array {
                $requests[] = $params;
                $n = count($requests);
                return ['errors' => $n === 1, 'took' => $n, 'items' => array_slice($items, ($n - 1) * 2, 2)];
            });
        $operations = (function () use (&$requests) {
            yield ['action' => 'index', 'document' => ['price' => 1]];
            yield ['action' => 'create', 'id' => 1, 'document' => ['price' => 2], 'routing' => 'tenant'];
            $this->assertCount(1, $requests, '读取下一批前必须已提交上一批。');
            yield ['action' => 'update', 'id' => 0, 'document' => ['price' => null]];
            yield ['action' => 'delete', 'id' => 2];
            yield ['action' => 'upsert', 'id' => 3, 'document' => ['price' => 4]];
        })();

        $result = (new BulkManager($client))->execute('live', $operations, ['refresh' => 'wait_for'], 2);

        $this->assertSame(['errors' => true, 'items' => $items, 'took' => 6, 'succeeded' => 3, 'failed' => 2], $result);
        $this->assertSame(['live', 'live', 'live'], array_column($requests, 'index'));
        $this->assertSame(['wait_for', 'wait_for', 'wait_for'], array_column($requests, 'refresh'));
        $this->assertSame('{"index":{}}', json_encode($requests[0]['body'][0]));
        $this->assertSame([
            ['price' => 1],
            ['create' => ['_id' => '1', 'routing' => 'tenant']],
            ['price' => 2],
        ], array_slice($requests[0]['body'], 1));
        $this->assertSame([
            ['update' => ['_id' => '0']],
            ['doc' => ['price' => null]],
            ['delete' => ['_id' => '2']],
        ], $requests[1]['body']);
        $this->assertSame([
            ['update' => ['_id' => '3']],
            ['doc' => ['price' => 4], 'doc_as_upsert' => true],
        ], $requests[2]['body']);
        $this->assertSame(3, Cache::get('es_index_cache_version:live'));
        $this->assertSame(3, Cache::get('es_index_cache_version:v1'));
    }

    #[TestWith(['indexMany', 'index', ['price' => 1]])]
    #[TestWith(['createMany', 'create', ['price' => 1]])]
    #[TestWith(['updateMany', 'update', ['doc' => ['price' => 1]]])]
    #[TestWith(['upsertMany', 'update', ['doc' => ['price' => 1], 'doc_as_upsert' => true]])]
    public function test_document_helpers_encode_the_same_records(string $method, string $verb, array $source): void
    {
        $this->seedIndexVersions('products');
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('bulk')->with([
            'index' => 'products',
            'body' => [[$verb => ['_id' => 'p']], $source],
            'routing' => 'tenant',
        ])->willReturn([
            'errors' => false, 'took' => 1,
            'items' => [[$verb => ['_index' => 'products', '_id' => 'p', 'status' => 200]]],
        ]);
        $rows = [['id' => 'p', 'document' => ['price' => 1]]];
        $result = (new BulkManager($client))->$method('products', $rows, ['routing' => 'tenant']);
        $this->assertFalse($result['errors']);
        $this->assertSame(1, $result['succeeded']);
        $this->assertSame(1, Cache::get('es_index_cache_version:products'));
    }

    public function test_delete_not_found_is_reported_even_if_elasticsearch_does_not_flag_it(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('bulk')->with([
            'index' => 'products', 'body' => [['delete' => ['_id' => '0']]],
        ])->willReturn([
            'errors' => false, 'took' => 3,
            'items' => [['delete' => ['_index' => 'products', '_id' => '0', 'status' => 404, 'result' => 'not_found']]],
        ]);
        $result = (new BulkManager($client))->deleteMany('products', [0]);
        $this->assertTrue($result['errors']);
        $this->assertSame(1, $result['failed']);
        $this->assertFalse(Cache::has('es_index_cache_version:products'));
    }

    public function test_empty_input_does_not_send_a_request(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('bulk');
        $result = (new BulkManager($client))->execute('products', []);
        $this->assertSame(['errors' => false, 'items' => [], 'took' => 0, 'succeeded' => 0, 'failed' => 0], $result);
    }

    #[TestWith([['action' => 'remove', 'id' => 1]])]
    #[TestWith([['action' => 'delete', 'id' => '']])]
    #[TestWith([['action' => 'delete', 'id' => false]])]
    #[TestWith([['action' => 'delete', 'id' => 1, 'document' => []]])]
    #[TestWith([['action' => 'delete', 'id' => 1, '_index' => 'another']])]
    #[TestWith([['action' => 'create', 'document' => ['a' => 1]]])]
    #[TestWith([['action' => 'index', 'document' => ['a', 'b']]])]
    #[TestWith([['action' => 'update', 'id' => 1]])]
    #[TestWith([['action' => 'update', 'id' => 1, 'document' => ['a' => 1], 'routing' => '']])]
    public function test_invalid_operations_abort_before_submitting_their_chunk(array $invalid): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('bulk');
        $this->expectException(InvalidArgumentException::class);
        (new BulkManager($client))->execute('products', [['action' => 'delete', 'id' => 1], $invalid]);
    }

    #[TestWith(['products', [], 0])]
    #[TestWith(['products', ['index' => 'another'], 1])]
    #[TestWith(['products', ['body' => []], 1])]
    #[TestWith(['products', ['filter_path' => 'errors'], 1])]
    #[TestWith(['*', [], 1])]
    public function test_invalid_request_options_fail_before_writing(string $index, array $options, int $size): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('bulk');
        $this->expectException(InvalidArgumentException::class);
        (new BulkManager($client))->deleteMany($index, [1], $options, $size);
    }

    #[TestWith([[]])]
    #[TestWith([[['delete' => ['_id' => '1', '_index' => 'products']]]])]
    #[TestWith([[['delete' => ['status' => 200]]]])]
    #[TestWith([[['index' => ['_id' => '1', '_index' => 'products', 'status' => 201]]]])]
    public function test_malformed_responses_cannot_appear_successful(array $items): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('bulk')->willReturn(['errors' => false, 'took' => 1, 'items' => $items]);
        $this->expectException(UnexpectedValueException::class);
        (new BulkManager($client))->deleteMany('products', [1]);
    }

    public function test_transport_failure_stops_the_stream_but_prior_writes_are_already_invalidated(): void
    {
        $this->seedIndexVersions('live', 'v1');
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->exactly(2))->method('bulk')->willReturnCallback(function (array $params): array {
            if ($params['body'][0]['delete']['_id'] === '2') {
                throw new RuntimeException('offline');
            }
            return [
                'errors' => false, 'took' => 1,
                'items' => [['delete' => ['_index' => 'v1', '_id' => '1', 'status' => 200]]],
            ];
        });
        try {
            (new BulkManager($client))->deleteMany('live', [1, 2, 3], chunkSize: 1);
            $this->fail('Expected a transport failure.');
        } catch (RuntimeException $e) {
            $this->assertSame('offline', $e->getMessage());
        }
        $this->assertSame(2, Cache::get('es_index_cache_version:live'));
        $this->assertSame(1, Cache::get('es_index_cache_version:v1'));
    }
}
