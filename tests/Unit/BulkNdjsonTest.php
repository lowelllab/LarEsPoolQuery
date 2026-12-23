<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Elastic\Transport\Serializer\NDJsonSerializer;
use Elasticsearch\Endpoints\Bulk as LegacyBulk;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Serializer;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\BulkNdjson;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class BulkNdjsonTest extends TestCase
{
    private function serializeWithSdk(array $body): string
    {
        if (class_exists(LegacyBulk::class)) {
            return (new LegacyBulk(new Elasticsearch7Serializer()))->setBody($body)->getBody();
        }
        return NDJsonSerializer::serialize($body, ['remove_null' => false]);
    }

    public function test_prepared_rows_retain_the_installed_sdk_wire_format_and_exact_length(): void
    {
        $operations = [
            [['index' => new stdClass()], ['金额' => 2.0, 'text' => "🍎/\r\n", 'null' => null]],
            [['create' => ['_id' => '1', 'routing' => '南/北']], ['nested' => [[], new stdClass()]]],
            [['update' => ['_id' => 'é']], ['doc' => ['invalid' => "\xFF"], 'doc_as_upsert' => true]],
            [['delete' => ['_id' => "id\n2"]]],
        ];
        $expected = $this->serializeWithSdk(array_merge(...$operations));
        $prepared = [];
        $total = 0;
        foreach ($operations as $lines) {
            $wire = $this->serializeWithSdk($lines);
            [$lines, $bytes] = BulkNdjson::prepare($lines);
            self::assertSame(strlen($wire), $bytes);
            self::assertIsArray($lines[0]);
            self::assertSame($wire, $this->serializeWithSdk($lines));
            $total += $bytes;
            array_push($prepared, ...$lines);
        }
        self::assertSame(7, substr_count($expected, "\n"));
        self::assertSame($expected, $this->serializeWithSdk($prepared));
        self::assertSame(strlen($expected), $total);
    }

    public function test_mutable_document_is_serialized_only_once(): void
    {
        $value = new class implements JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): string
            {
                return str_repeat('a', ++$this->calls);
            }
        };
        $lines = [['index' => new stdClass()], ['value' => $value]];
        [$lines, $bytes] = BulkNdjson::prepare($lines);
        $wire = $this->serializeWithSdk($lines);
        self::assertSame(1, $value->calls);
        self::assertSame('{"index":{}}' . "\n" . '{"value":"a"}' . "\n", $wire);
        self::assertSame(strlen($wire), $bytes);
    }

    #[TestWith([[]])]
    #[TestWith([['max_bytes' => 10000]])]
    public function test_each_action_freezes_nested_objects_and_references_before_advancing_input(array $options): void
    {
        $value = new class implements JsonSerializable {
            public int $calls = 0;
            public int $rank = 0;

            public function jsonSerialize(): array
            {
                ++$this->calls;
                return [$this->rank, new stdClass(), [], (object) [0 => PHP_INT_MAX], null, 1.0];
            }
        };
        $rows = (static function () use ($value) {
            $rank = 0;
            $nested = ['rank' => &$rank];
            $document = ['nested' => [&$nested], 'meta' => (object) ['values' => $value]];
            foreach (['index', 'create', 'update', 'upsert'] as $i => $action) {
                $rank = $value->rank = $i + 1;
                yield ['action' => $action, 'id' => &$rank, 'document' => $document];
            }
            $rank = $value->rank = 99;
        })();

        $expected = $items = [];
        foreach ([1 => 'index', 2 => 'create', 3 => 'update', 4 => 'update'] as $id => $action) {
            $doc = ['nested' => [['rank' => $id]], 'meta' => [
                'values' => [$id, new stdClass(), [], (object) [0 => PHP_INT_MAX], null, 1.0],
            ]];
            $expected[] = [$action => ['_id' => (string) $id]];
            $expected[] = match ($id) {
                3 => ['doc' => $doc],
                4 => ['doc' => $doc, 'doc_as_upsert' => true],
                default => $doc,
            };
            $items[] = [$action => ['status' => 201, '_index' => 'products', '_id' => (string) $id, 'result' => 'created']];
        }
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('bulk')->willReturnCallback(
            function (array $params) use ($expected, $items, $options): array {
                $body = $params['body'];
                if (!$options) {
                    // 自定义客户端的默认正文仍为数组，原有嵌套数组也保留。
                    self::assertSame([['rank' => 1]], $body[1]['nested']);
                }
                self::assertSame($this->serializeWithSdk($expected), $this->serializeWithSdk($body));
                return ['errors' => false, 'items' => $items, 'took' => 1];
            },
        );

        $result = (new BulkManager($client))->execute('products', $rows, $options);
        self::assertSame(4, $result['succeeded']);
        self::assertSame(4, $value->calls);
    }

    #[TestWith([[]])]
    #[TestWith([['max_bytes' => 10000]])]
    public function test_bad_serializer_stops_at_the_same_input_offset_with_either_batch_limit(array $options): void
    {
        $value = new class implements JsonSerializable {
            public function jsonSerialize(): never
            {
                throw new RuntimeException('private detail');
            }
        };
        $client = $this->createMock(DocumentClientInterface::class);
        $item = ['index' => ['status' => 201, '_index' => 'products', '_id' => '1', 'result' => 'created']];
        $client->expects($this->once())->method('bulk')->willReturn([
            'errors' => false, 'items' => [$item, $item], 'took' => 1,
        ]);
        $valid = ['id' => 1, 'document' => ['n' => 1]];
        $rows = [$valid, $valid, $valid, ['id' => 2, 'document' => ['secret' => $value]]];
        try {
            (new BulkManager($client))->indexMany('products', $rows, $options, 2);
            self::fail('Expected the second batch to abort.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('offset 3 (first unsubmitted offset 2)', $e->getMessage());
            self::assertStringNotContainsString('private', $e->getMessage());
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious()?->getPrevious());
        }
    }

    public function test_object_depth_includes_the_entire_bulk_source_line(): void
    {
        $source = ['nested' => new stdClass()];
        for ($i = 2; $i < 512; ++$i) {
            $source = [$source];
        }
        self::assertSame(
            json_encode($source, JSON_THROW_ON_ERROR),
            json_encode(BulkNdjson::snapshot($source), JSON_THROW_ON_ERROR),
        );
        $this->expectException(InvalidArgumentException::class);
        BulkNdjson::snapshot(['doc' => $source]);
    }

    #[TestWith([[]])]
    #[TestWith([['max_bytes' => 10000]])]
    public function test_recursive_array_does_not_repeat_serialization_or_submit_the_batch(array $options): void
    {
        $value = new class implements JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): int
            {
                return ++$this->calls;
            }
        };
        $source = ['rank' => $value];
        $source['recursive'] = &$source;
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('bulk');
        try {
            (new BulkManager($client))->indexMany('products', [['document' => $source]], $options);
            self::fail('Expected recursive input to be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('offset 0 (first unsubmitted offset 0)', $e->getMessage());
            self::assertSame(1, $value->calls);
        }
    }

    public function test_invalid_document_is_rejected_without_exposing_its_contents(): void
    {
        $lines = [['create' => ['_id' => 'secret-id']], ['secret-value' => INF]];
        try {
            BulkNdjson::prepare($lines);
            self::fail('Expected an encoding exception.');
        } catch (InvalidArgumentException $e) {
            self::assertInstanceOf(JsonException::class, $e->getPrevious());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function test_serializer_exception_keeps_its_cause_for_the_caller(): void
    {
        $value = new class implements JsonSerializable {
            public function jsonSerialize(): never
            {
                throw new RuntimeException('secret callback detail');
            }
        };
        $lines = [['index' => new stdClass()], ['value' => $value]];
        try {
            BulkNdjson::prepare($lines);
            self::fail('Expected an encoding exception.');
        } catch (InvalidArgumentException $e) {
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }
}
