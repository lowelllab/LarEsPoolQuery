<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Client\Elasticsearch7Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use Stringable;
use UnexpectedValueException;

final class WriteConfirmationTest extends TestCase
{
    #[TestWith(['createIndex', ['acknowledged' => true, 'shards_acknowledged' => false], 'partial', 'partial_response'])]
    #[TestWith(['createIndex', ['acknowledged' => true, 'shards_acknowledged' => null], 'failure', 'invalid_response'])]
    #[TestWith(['deleteIndex', [], 'failure', 'invalid_response'])]
    #[TestWith(['putMapping', ['acknowledged' => false], 'failure', 'server'])]
    #[TestWith(['putSettings', ['acknowledged' => true], 'success', null])]
    #[TestWith(['updateAliases', ['acknowledged' => true, 'errors' => true], 'partial', 'partial_response'])]
    #[TestWith(['updateAliases', ['acknowledged' => true], 'success', null])]
    #[TestWith(['refreshIndex', ['_shards' => ['successful' => 1]], 'failure', 'invalid_response'])]
    #[TestWith(['refreshIndex', ['_shards' => ['failed' => 1]], 'partial', 'partial_response'])]
    #[TestWith(['create', ['result' => 'created'], 'success', null])]
    #[TestWith(['index', ['_id' => 'private-id'], 'failure', 'invalid_response'])]
    #[TestWith(['update', ['result' => 'noop'], 'success', null])]
    #[TestWith(['delete', ['result' => 'not_found'], 'failure', 'invalid_response'])]
    #[TestWith(['updateByQuery', ['updated' => 0, 'failures' => [], 'timed_out' => false], 'success', null])]
    #[TestWith(['updateByQuery', ['updated' => 1, 'timed_out' => false], 'failure', 'invalid_response'])]
    #[TestWith(['deleteByQuery', ['deleted' => 1, 'timed_out' => true], 'partial', 'timeout'])]
    #[TestWith(['deleteByQuery', ['updated' => 1, 'failures' => [], 'timed_out' => false], 'failure', 'invalid_response'])]
    #[TestWith(['bulk', ['errors' => false, 'took' => 0], 'failure', 'invalid_response'])]
    #[TestWith(['bulk', ['errors' => false, 'took' => 0, 'items' => []], 'failure', 'invalid_response'])]
    #[TestWith(['bulk', ['errors' => false, 'took' => 1, 'items' => [['index' => ['status' => 201]]]], 'failure', 'invalid_response'])]
    public function test_transport_success_is_distinct_from_write_confirmation(
        string $operation,
        array $body,
        string $outcome,
        ?string $reason,
    ): void {
        $logger = new class extends AbstractLogger {
            public array $calls = [];
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->calls[] = [$level, $context];
            }
        };
        $monitor = new RequestMonitor(['observability' => ['logger' => $logger]]);
        $response = $monitor->run($operation, static function () use ($monitor, $body) {
            $monitor->beginAttempt();
            $monitor->endAttempt(200);
            return $body;
        });
        $this->assertSame($body, $response);
        $this->assertCount(1, $logger->calls);
        [$level, $event] = $logger->calls[0];
        $this->assertSame($outcome === 'success' ? 'info' : 'warning', $level);
        $this->assertSame('success', $event['transport_outcome']);
        $this->assertSame($outcome, $event['outcome']);
        $this->assertSame($reason, $event['error_type']);
        $this->assertSame($outcome === 'success', $event['write_confirmed']);
        $this->assertSame(1, $event['attempts']);
        $this->assertStringNotContainsString('private-', json_encode($event, JSON_THROW_ON_ERROR));
    }

    #[TestWith([Elasticsearch7Adapter::class])]
    #[TestWith([Elasticsearch8Adapter::class])]
    #[TestWith([Elasticsearch9Adapter::class])]
    public function test_bulk_count_and_action_mismatches_fail_in_both_manager_and_observer(string $adapter): void
    {
        $events = [];
        $monitor = new RequestMonitor(['observability' => [
            'dsl_metrics' => true,
            'observer' => static function (array $event) use (&$events): void {
                if ($event['operation'] === 'bulk') {
                    $events[] = $event;
                }
            },
        ]]);
        $sdk = new class extends FakeEsClient {
            public array $items = [];
            public int $writes = 0;
            public function bulk(array $params): array
            {
                ++$this->writes;
                return ['took' => 1, 'errors' => false, 'items' => $this->items];
            }

            public function getAlias(array $params): array
            {
                return [$params['index'] => ['aliases' => []]];
            }
        };
        $manager = new BulkManager(new $adapter($sdk, $monitor));
        $detail = ['status' => 200, '_index' => 'private-index', '_id' => 'private-id'];
        $index = ['index' => $detail + ['result' => 'updated']];
        $delete = ['delete' => $detail + ['result' => 'deleted']];
        foreach ([[$index], [$index, $delete, $delete], [$delete, $index], [$index, $delete]] as $i => $items) {
            $sdk->items = $items;
            try {
                $manager->execute('private-index', [
                    ['action' => 'index', 'document' => ['delete' => 'private-value']],
                    ['action' => 'delete', 'id' => 'private-id'],
                ]);
                $this->assertSame(3, $i);
            } catch (UnexpectedValueException) {
                $this->assertLessThan(3, $i);
            }
            $this->assertSame($i + 1, $sdk->writes);
            $this->assertCount($i + 1, $events);
            $this->assertSame($i === 3, $events[$i]['write_confirmed']);
            $this->assertSame($i === 3 ? null : 'invalid_response', $events[$i]['error_type']);
        }
        $this->assertSame([2], array_column($events, 'bulk_succeeded'));
        $this->assertSame([0], array_column($events, 'bulk_failed'));
        $this->assertSame([], array_column($events, 'dsl_bytes'));
        $this->assertStringNotContainsString('private-', json_encode($events, JSON_THROW_ON_ERROR));
    }
}
