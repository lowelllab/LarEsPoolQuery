<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use UnexpectedValueException;

final class PhysicalBulkTargetTest extends TestCase
{
    private const STRICT = ['require_physical_index' => true];
    private const META = ['v1' => ['settings' => ['index' => ['uuid' => 'first']], 'aliases' => ['live' => []]]];
    private const REBUILT = ['v1' => ['settings' => ['index' => ['uuid' => 'second']]]];
    private const ITEM = ['delete' => ['status' => 200, '_index' => 'v1', '_id' => '1']];
    private const RESPONSE = ['errors' => false, 'took' => 1, 'items' => [self::ITEM]];

    private function client(): MockObject&DocumentClientInterface&IndexClientInterface
    {
        return $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
    }

    #[TestWith([['require_physical_index' => true, 'require_alias' => 'true']])]
    #[TestWith([['require_physical_index' => 'true', 'require_alias' => true]])]
    #[TestWith([['require_physical_index' => 'flase']])]
    #[TestWith([['require_physical_index' => 1]])]
    #[TestWith([['require_physical_index' => null]])]
    public function test_invalid_options_are_rejected_before_accessing_es(array $options): void
    {
        $client = $this->client();
        $client->expects($this->never())->method('getIndex');
        $client->expects($this->never())->method('bulk');
        $this->expectException(InvalidArgumentException::class);
        (new BulkManager($client))->deleteMany('v1', [1], $options);
    }

    public function test_document_only_clients_cannot_silently_disable_verification(): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->never())->method('bulk');
        $this->expectException(InvalidArgumentException::class);
        (new BulkManager($client))->deleteMany('v1', [1], self::STRICT);
    }

    #[TestWith([false])]
    #[TestWith(['false'])]
    public function test_explicit_false_preserves_alias_writes_without_metadata_access(bool|string $flag): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $client->expects($this->once())->method('bulk')->with([
            'index' => 'live', 'require_alias' => true, 'body' => [['delete' => ['_id' => '1']]],
        ])->willReturn(self::RESPONSE);
        $result = (new BulkManager($client))->deleteMany('live', [1], [
            'require_physical_index' => $flag, 'require_alias' => true,
        ]);
        $this->assertSame(1, $result['succeeded']);
    }

    #[TestWith([['other' => ['settings' => ['index' => ['uuid' => 'a']]]], InvalidArgumentException::class])]
    #[TestWith([self::META + ['other' => []], InvalidArgumentException::class])]
    #[TestWith([[], UnexpectedValueException::class])]
    #[TestWith([['v1' => []], UnexpectedValueException::class])]
    #[TestWith([['v1' => ['settings' => ['index' => ['uuid' => ' ']]]], UnexpectedValueException::class])]
    #[TestWith([['v1' => ['settings' => ['index' => ['uuid' => '_na_']]]], UnexpectedValueException::class])]
    public function test_aliases_and_unverifiable_targets_are_rejected(array $metadata, string $exception): void
    {
        $client = $this->client();
        $client->expects($this->once())->method('getIndex')->willReturn($metadata);
        $client->expects($this->never())->method('bulk');
        $this->expectException($exception);
        (new BulkManager($client))->deleteMany('v1', [1], self::STRICT);
    }

    public function test_checks_are_lazy_and_repeat_for_the_final_partial_batch_without_rewriting_routing(): void
    {
        $this->seedIndexVersions('live');
        $client = $this->client();
        $order = [];
        $client->expects($this->exactly(2))->method('getIndex')->willReturnCallback(
            function (array $params) use (&$order): array {
                $order[] = 'check';
                $this->assertSame('v1', $params['index']);
                return self::META;
            },
        );
        $client->expects($this->exactly(2))->method('bulk')->willReturnCallback(
            function (array $params) use (&$order): array {
                $order[] = 'write';
                $this->assertArrayNotHasKey('require_physical_index', $params);
                $this->assertSame('v1', $params['index']);
                $this->assertSame('tenant', $params['routing']);
                $this->assertSame('route', $params['body'][0]['delete']['routing']);
                $this->assertSame('wait_for', $params['refresh']);
                $items = array_fill(0, count($params['body']), self::ITEM);
                return ['errors' => false, 'took' => 1, 'items' => $items];
            },
        );
        $operations = array_fill(0, 3, ['action' => 'delete', 'id' => 1, 'routing' => 'route']);
        $bulk = new BulkManager($client, 'wait_for');
        $this->assertSame(0, $bulk->execute('v1', [], self::STRICT)['succeeded']);
        $batches = $bulk->executeBatches('v1', $operations, [
            'require_physical_index' => 'true', 'require_alias' => 'false', 'routing' => 'tenant',
        ], 2);
        $this->assertSame([], $order);
        $this->assertSame(2, $batches->current()['succeeded']);
        $this->assertSame(['check', 'write'], $order);
        $batches->next();
        $this->assertSame(1, $batches->current()['succeeded']);
        $this->assertSame(['check', 'write', 'check', 'write'], $order);
        $this->assertSame(2, Cache::get('es_index_cache_version:live'));
    }

    public function test_a_new_uuid_stops_the_current_call_only(): void
    {
        $this->seedIndexVersions('v1');
        $client = $this->client();
        $client->expects($this->exactly(3))->method('getIndex')->willReturn(self::META, self::REBUILT, self::REBUILT);
        $client->expects($this->exactly(2))->method('bulk')->willReturn(self::RESPONSE);
        $bulk = new BulkManager($client);
        try {
            $bulk->deleteMany('v1', [1, 2, 3], self::STRICT, 1);
            $this->fail('An index rebuilt after the first batch must stop the next write.');
        } catch (UnexpectedValueException $error) {
            $this->assertStringContainsString('UUID', $error->getMessage());
            $this->assertSame(1, Cache::get('es_index_cache_version:v1'));
        }
        $this->assertSame(1, $bulk->deleteMany('v1', [1], self::STRICT)['succeeded']);
    }

    public function test_unavailable_metadata_propagates_without_writes(): void
    {
        $client = $this->client();
        $client->expects($this->once())->method('getIndex')->willThrowException(new RuntimeException('forbidden', 403));
        $client->expects($this->never())->method('bulk');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(403);
        (new BulkManager($client))->indexMany('v1', [['document' => ['num' => 1]]], self::STRICT);
    }

    public function test_lost_response_invalidates_preflight_aliases_even_when_metadata_becomes_unavailable(): void
    {
        $this->seedIndexVersions('v1', 'live');
        $client = $this->client();
        $client->expects($this->once())->method('getIndex')->willReturn(self::META);
        $client->expects($this->once())->method('bulk')->willThrowException(new \RuntimeException('response lost'));
        $client->expects($this->once())->method('getAlias')->willThrowException(new \RuntimeException('offline'));
        try {
            (new BulkManager($client))->deleteMany('v1', [1, 2], self::STRICT, 1);
            $this->fail('A lost response must abort subsequent writes.');
        } catch (\RuntimeException $e) {
            $this->assertSame('response lost', $e->getMessage());
            $this->assertSame(1, Cache::get('es_index_cache_version:v1'));
            $this->assertSame(1, Cache::get('es_index_cache_version:live'));
        }
    }

    public function test_redirected_writes_invalidate_every_successful_target_and_abort_later_batches(): void
    {
        $this->seedIndexVersions('v1', 'live', 'redirected', 'another');
        $client = $this->client();
        $client->expects($this->once())->method('getIndex')->willReturn(self::META);
        $client->expects($this->once())->method('bulk')->willReturn([
            'errors' => true, 'took' => 1, 'items' => [
                ['index' => ['status' => 201, '_index' => 'redirected', '_id' => '1']],
                ['index' => ['status' => 403, 'error' => ['type' => 'forbidden']]],
                ['index' => ['status' => 201, '_index' => 'another', '_id' => '3']],
            ],
        ]);
        try {
            (new BulkManager($client))->indexMany('v1', array_fill(0, 4, ['document' => ['x' => 1]]), self::STRICT, 3);
            $this->fail('The first batch wrote to unexpected indices.');
        } catch (UnexpectedValueException) {
            foreach (['v1', 'live', 'redirected', 'another'] as $target) {
                $this->assertSame(1, Cache::get("es_index_cache_version:{$target}"));
            }
        }
    }
}
