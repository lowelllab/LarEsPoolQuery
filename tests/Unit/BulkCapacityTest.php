<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class BulkCapacityTest extends TestCase
{
    private function deleteBytes(): int
    {
        return strlen('{"delete":{"_id":"1"}}' . "\n");
    }

    private function recordDeletes(array &$sent, array $missing = []): BulkManager
    {
        $client = $this->createStub(DocumentClientInterface::class);
        $client->method('bulk')->willReturnCallback(static function (array $params) use (&$sent, $missing): array {
            $ids = array_column(array_column($params['body'], 'delete'), '_id');
            $sent[] = $ids;
            $items = [];
            foreach ($ids as $id) {
                $absent = in_array($id, $missing, true);
                $items[] = ['delete' => [
                    '_index' => 'products', '_id' => $id, 'status' => $absent ? 404 : 200,
                    'result' => $absent ? 'not_found' : 'deleted',
                ]];
            }
            return ['errors' => false, 'took' => 1, 'items' => $items];
        });
        return new BulkManager($client);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_first_limit_wins_and_offsets_follow_input_order_not_generator_keys(bool $stream): void
    {
        $ids = ['1', '2', '333', '4', '5', '6'];
        $operations = (static function () use ($ids) {
            foreach ($ids as $id) {
                yield 'same-key' => ['action' => 'delete', 'id' => $id];
            }
        })();
        $sent = [];
        $manager = $this->recordDeletes($sent, ['2', '333', '5']);
        $unit = $this->deleteBytes();
        // 前两条先达到条数上限。第三、四条合计超过字节上限 1 字节。
        $options = ['max_bytes' => 2 * $unit + 1, 'include_write_effects' => true];
        if ($stream) {
            $batches = iterator_to_array($manager->executeBatches('products', $operations, $options, 2));
            self::assertSame([0, 1, 2, 3], array_keys($batches));
            self::assertSame([0, 2, 3, 5], array_column($batches, 'input_offset'));
            self::assertSame([[1], [2], [4], []], array_column($batches, 'failed_offsets'));
            self::assertSame([2 * $unit, $unit + 2, 2 * $unit, $unit], array_column($batches, 'ndjson_bytes'));
            self::assertSame([1, 0, 1, 1], array_column(array_column($batches, 'write_effects'), 'applied'));
        } else {
            $result = $manager->execute('products', $operations, $options, 2);
            self::assertSame($ids, array_column(array_column($result['items'], 'delete'), '_id'));
            self::assertSame([1, 2, 4], $result['failed_offsets']);
            self::assertSame(6 * $unit + 2, $result['ndjson_bytes']);
            self::assertSame(3, $result['write_effects']['applied']);
            self::assertSame(3, $result['write_effects']['failed']);
            self::assertArrayNotHasKey('input_offset', $result);
        }
        self::assertSame([['1', '2'], ['333'], ['4', '5'], ['6']], $sent);
    }

    #[TestWith([0, 5, 2])]
    #[TestWith([1, 2, 2])]
    #[TestWith([1, 5, 3])]
    public function test_exact_limit_yields_immediately_and_overflow_reads_only_one_unsent_row(
        int $delta, int $chunkSize, int $expectedReads,
    ): void {
        $reads = 0;
        $sent = [];
        $operations = (static function () use (&$reads) {
            foreach ([1, 2, 3, 4] as $id) {
                ++$reads;
                yield ['action' => 'delete', 'id' => $id];
            }
        })();
        $options = ['max_bytes' => 2 * $this->deleteBytes() + $delta, 'include_write_effects' => 'false'];
        $stream = $this->recordDeletes($sent)->executeBatches('products', $operations, $options, $chunkSize);
        self::assertSame(0, $reads);
        $first = $stream->current();
        unset($stream);
        self::assertSame($expectedReads, $reads);
        self::assertSame([['1', '2']], $sent);
        self::assertSame([], $first['failed_offsets']);
        self::assertArrayNotHasKey('write_effects', $first);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_bad_item_reports_global_offset_and_only_previous_complete_batch_was_sent(bool $oversized): void
    {
        $sent = [];
        $operations = [
            ['action' => 'delete', 'id' => 1],
            ['action' => 'delete', 'id' => 2],
            ['action' => 'delete', 'id' => 3],
            ['action' => 'index', 'document' => ['private' => $oversized ? str_repeat('🍎', 20) : INF]],
        ];
        try {
            $this->recordDeletes($sent)->execute('products', $operations, ['max_bytes' => 80], 2);
            self::fail('Expected the invalid input to interrupt the stream.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('offset 3 (first unsubmitted offset 2)', $e->getMessage());
            self::assertStringContainsString($oversized ? 'max_bytes' : 'NDJSON', $e->getMessage());
            self::assertStringNotContainsString('private', $e->getMessage());
        }
        self::assertSame([['1', '2']], $sent);
    }

    #[TestWith(['max_bytes', null])]
    #[TestWith(['max_bytes', '50'])]
    #[TestWith(['max_bytes', 50.0])]
    #[TestWith(['max_bytes', true])]
    #[TestWith(['max_bytes', 0])]
    #[TestWith(['max_bytes', -1])]
    #[TestWith(['include_write_effects', null])]
    #[TestWith(['include_write_effects', 'yes'])]
    #[TestWith(['include_write_effects', 1.0])]
    #[TestWith(['include_write_effects', 0])]
    public function test_invalid_options_fail_before_consuming_input(string $key, mixed $value): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('bulk');
        $operations = (static function () {
            self::fail('Input must not be read.');
            yield;
        })();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key);
        (new BulkManager($client))->execute('products', $operations, [$key => $value]);
    }

    #[TestWith(['indexMany', 'index', '{"n":1.0}'])]
    #[TestWith(['createMany', 'create', '{"n":1.0}'])]
    #[TestWith(['updateMany', 'update', '{"doc":{"n":1.0}}'])]
    #[TestWith(['upsertMany', 'update', '{"doc":{"n":1.0},"doc_as_upsert":true}'])]
    #[TestWith(['deleteMany', 'delete', null])]
    public function test_helpers_keep_byte_and_effect_options_local(string $method, string $verb, ?string $source): void
    {
        $body = [[$verb => ['_id' => '1']]];
        $bytes = strlen(json_encode($body[0], JSON_THROW_ON_ERROR)) + 1;
        if ($source !== null) {
            $body[] = $source;
            $bytes += strlen($source) + 1;
        }
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('bulk')->with([
            'index' => 'products', 'body' => $body, 'refresh' => 'wait_for',
        ])->willReturn(['errors' => true, 'took' => 1, 'items' => [[$verb => ['status' => 409]]]]);
        $input = $source === null ? [1] : [['id' => 1, 'document' => ['n' => 1.0]]];
        $options = ['refresh' => 'wait_for', 'max_bytes' => $bytes, 'include_write_effects' => 'true'];
        $result = (new BulkManager($client))->$method('products', $input, $options);
        self::assertSame($bytes, $result['ndjson_bytes']);
        self::assertSame(1, $result['write_effects']['conflicts']);
        self::assertSame([0], $result['failed_offsets']);
    }

    public function test_empty_input_and_effects_only_do_not_require_encoding(): void
    {
        $sent = [];
        $manager = $this->recordDeletes($sent, ['2']);
        $options = ['include_write_effects' => true];
        $empty = $manager->execute('products', [], $options + ['max_bytes' => 1]);
        self::assertSame([], $sent);
        self::assertSame(0, $empty['ndjson_bytes']);
        self::assertSame(0, $empty['write_effects']['applied']);
        self::assertSame([], $empty['failed_offsets']);
        $result = $manager->deleteMany('products', [1, 2], $options, 1);
        self::assertSame([1], $result['failed_offsets']);
        self::assertArrayNotHasKey('ndjson_bytes', $result);
        self::assertSame(1, $result['write_effects']['applied']);
    }

    #[TestWith([false])]
    #[TestWith([['action' => 'delete', 'id' => 'x']])]
    public function test_many_helpers_locate_invalid_rows_after_a_submitted_batch(mixed $row): void
    {
        $valid = ['id' => 'x', 'document' => ['price' => 1]];
        $client = $this->createMock(DocumentClientInterface::class);
        $item = ['index' => ['status' => 200, '_index' => 'v1', '_id' => 'x', 'result' => 'updated']];
        $client->expects($this->once())->method('bulk')->willReturn([
            'errors' => false, 'took' => 1, 'items' => [$item, $item],
        ]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('offset 3 (first unsubmitted offset 2)');
        (new BulkManager($client))->indexMany('v1', [$valid, $valid, $valid, $row], ['max_bytes' => 100], 2);
    }
}
