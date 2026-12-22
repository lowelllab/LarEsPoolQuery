<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Elastic\Transport\Serializer\NDJsonSerializer;
use Elasticsearch\Endpoints\Bulk as LegacyBulk;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Serializer;
use Lowell\EsQueryBuilder\Document\BulkNdjson;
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
