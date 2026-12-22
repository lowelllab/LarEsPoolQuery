<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Throwable;
use UnexpectedValueException;

final class RequestResilienceTest extends TestCase
{
    private array $servers = [];
    private array $events = [];
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $this->log = tempnam(sys_get_temp_dir(), 'esqb_http_');
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->servers as $server) {
                $server->stop(0.2);
            }
            if (isset($this->log) && is_file($this->log)) {
                unlink($this->log);
            }
        } finally {
            parent::tearDown();
        }
    }

    /** 独立的本地端口指向同一真实节点。按实际请求顺序延迟，不依赖 SDK 的随机节点顺序。 */
    private function client(int $nodes, int $delays, array $overrides = [], int $status = 0): EsClientInterface
    {
        $hosts = [];
        for ($i = 0; $i < $nodes; $i++) {
            $server = new Process([
                PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/../Support/response-delay-router.php',
            ], null, [
                'ESQB_PROXY_LOG' => $this->log,
                'ESQB_PROXY_DELAY_COUNT' => (string) $delays,
                'ESQB_PROXY_ERROR' => (string) $status,
                'PHP_CLI_SERVER_WORKERS' => false,
            ]);
            $this->servers[] = $server;
            $server->setTimeout(10)->start();
            $output = '';
            $server->waitUntil(static function ($type, $chunk) use (&$output) {
                $output .= $chunk;
                return str_contains($output, 'started');
            });
            $this->assertSame(1, preg_match('#http://127\.0\.0\.1:[1-9][0-9]*#', $output, $match));
            $hosts[] = $match[0];
        }

        return EsClientFactory::fromConfig($overrides + [
            'hosts' => $hosts,
            'username' => getenv('ES_USERNAME') ?: 'elastic',
            'password' => getenv('ES_PASSWORD'),
            'connect_timeout' => 0.3,
            'request_timeout' => 0.6,
            'total_timeout' => 3.0,
            'node_pool' => ['resurrect' => false],
            'observability' => [
                'slow_ms' => 350,
                'observer' => function (array $event) {
                    $this->events[] = $event;
                },
            ],
        ]);
    }

    private function statuses(): array
    {
        return array_map('intval', file($this->log, FILE_IGNORE_NEW_LINES));
    }

    private function event(string $operation, int $attempts, ?string $error = null): array
    {
        $events = array_filter($this->events, static fn ($event) =>
            $event['type'] === 'request' && $event['operation'] === $operation);
        $this->assertCount(1, $events);
        $event = reset($events);
        $this->assertSame($error === null ? 'success' : 'failure', $event['outcome']);
        $this->assertSame($error, $event['error_type']);
        $this->assertSame($attempts, $event['attempts']);
        $this->assertSame(max(0, $attempts - 1), $event['retries']);
        $this->assertGreaterThan(0, $event['duration_ms']);
        return $event;
    }

    private function mustFail(callable $execute): void
    {
        try {
            $execute();
        } catch (Throwable $failure) {
            $this->assertNotInstanceOf(\Error::class, $failure);
            return;
        }
        $this->fail('Expected a failed HTTP request.');
    }

    public function test_single_attempt_deadline_with_retries_disabled(): void
    {
        $client = $this->client(2, 1, ['retries' => 0]);
        $this->mustFail(fn () => $client->info());
        $this->assertSame([200], $this->statuses());
        $event = $this->event('info', 1, 'timeout');
        $this->assertFalse($event['budget_exhausted']);
        $this->assertGreaterThan(400, $event['duration_ms']);
        $this->assertLessThan(2000, $event['duration_ms']);
    }

    public function test_timed_out_read_switches_nodes_with_one_logical_event(): void
    {
        $client = $this->client(2, 1, ['retries' => 1]);
        $this->assertNotEmpty($client->info()['version']['number']);
        $this->assertSame([200, 200], $this->statuses());
        $event = $this->event('info', 2);
        $this->assertSame(200, $event['status']);
        $this->assertSame('timeout', $event['retry_reason']);
        $this->assertTrue($event['slow']);
        $this->assertGreaterThan(400, $event['duration_ms']);
    }

    public function test_connection_refused_is_distinct_from_a_response_timeout(): void
    {
        $client = $this->client(1, 0, ['retries' => 0]);
        $this->servers[0]->stop(0.2);
        $this->mustFail(fn () => $client->info());
        $this->assertSame([], $this->statuses());
        $this->assertNull($this->event('info', 1, 'connection')['status']);

        // 禁用复活后第二次调用直接由节点池拒绝，无 HTTP 尝试或底层连接异常。
        $this->events = [];
        $this->mustFail(fn () => $client->info());
        $this->assertNull($this->event('info', 0, 'connection')['status']);
    }

    public function test_total_budget_shortens_second_attempt_and_prevents_a_third(): void
    {
        $client = $this->client(3, 3, ['request_timeout' => 1.0, 'total_timeout' => 1.35, 'retries' => 2]);
        $start = hrtime(true);
        $this->mustFail(fn () => $client->info());
        $elapsed = (hrtime(true) - $start) / 1000000;
        $this->assertSame([200, 200], $this->statuses(), json_encode($this->events, JSON_THROW_ON_ERROR));
        $this->assertTrue($this->event('info', 2, 'timeout')['budget_exhausted']);
        $this->assertGreaterThan(1100, $elapsed);
        $this->assertLessThan(1900, $elapsed);
    }

    public function test_timed_out_auto_id_write_is_committed_once_and_search_metrics_omit_data(): void
    {
        $index = 'lowell_esqb_test_fault_' . bin2hex(random_bytes(6));
        $indices = $this->app->make(IndexManager::class);
        $indices->create($index, ['settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0]]);
        try {
            $client = $this->client(2, 1, ['request_timeout' => 1.0, 'retries' => 1]);
            $secret = bin2hex(random_bytes(8));
            $this->mustFail(fn () => $client->index([
                'index' => $index, 'refresh' => true, 'body' => ['sku' => $secret],
            ]));
            $this->assertSame([201], $this->statuses());
            $write = $this->event('index', 1, 'timeout');
            $this->assertSame('failure', $write['transport_outcome']);
            $this->assertFalse($write['write_confirmed']);

            $response = $client->search(['index' => $index, 'body' => ['query' => [
                'term' => ['sku.keyword' => $secret],
            ]]]);
            $this->assertSame(1, $response['hits']['total']['value']);
            $this->assertSame([201, 200], $this->statuses());
            $event = $this->event('search', 1);
            $this->assertSame('success', $event['transport_outcome']);
            $this->assertNull($event['write_confirmed']);
            $this->assertEquals($response['took'], $event['took_ms']);
            $this->assertSame(0, $event['failed_shards']);
            $telemetry = json_encode($this->events, JSON_THROW_ON_ERROR);
            foreach ([$index, $secret, 'sku.keyword', 'Authorization'] as $sensitive) {
                $this->assertStringNotContainsString($sensitive, $telemetry);
            }
        } finally {
            $indices->delete($index);
        }
    }

    public function test_index_can_exist_with_successful_http_before_all_requested_shards_are_ready(): void
    {
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_shards_' . bin2hex(random_bytes(8));
        $previous = Telemetry::forClient($client);
        Telemetry::register($client, ['observer' => function (array $event) {
            if ($event['operation'] === 'createIndex') {
                $this->events[] = $event;
            }
        }]);
        try {
            // 只允许分配到一个节点。主分片与副本不能同驻，因此等待全部分片将到期。
            $response = $client->createIndex([
                'index' => $index, 'wait_for_active_shards' => 'all', 'timeout' => '2s',
                'body' => ['settings' => [
                    'number_of_shards' => 1, 'number_of_replicas' => 1,
                    'index.routing.allocation.include._name' => $client->info()['name'],
                ]],
            ]);
            $this->assertTrue($response['acknowledged']);
            $this->assertFalse($response['shards_acknowledged']);
            $this->assertTrue($indices->exists($index));
            $this->assertCount(1, $this->events);
            $event = $this->events[0];
            $this->assertSame('success', $event['transport_outcome']);
            $this->assertFalse($event['write_confirmed']);
            $this->assertSame('partial', $event['outcome']);
            $this->assertSame('partial_response', $event['error_type']);
            $this->assertSame(1, $event['attempts']);
        } finally {
            Telemetry::register($client, $previous);
            if ($indices->exists($index)) {
                $indices->delete($index);
            }
        }
    }

    public function test_filtered_bulk_response_is_unconfirmed_even_when_http_succeeds_and_the_write_commits(): void
    {
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_confirm_' . bin2hex(random_bytes(6));
        $previous = Telemetry::forClient($client);
        Telemetry::register($client, ['observer' => function (array $event) {
            if (in_array($event['operation'], ['createIndex', 'bulk', 'refreshIndex'], true)) {
                $this->events[] = $event;
            }
        }]);
        try {
            $indices->create($index, ['settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0]]);
            // 由真实 ES 过滤掉 items。自动 ID 的写入已提交，重复请求会产生额外文档。
            $response = $client->bulk([
                'index' => $index, 'filter_path' => 'took,errors',
                'body' => [['index' => (object) []], ['sku' => 'private-value']],
            ]);
            $this->assertArrayNotHasKey('items', $response);
            $this->assertFalse($response['errors']);
            $indices->refresh($index);
            $this->assertSame(1, $client->count(['index' => $index])['count']);
            $this->assertSame(['createIndex', 'bulk', 'refreshIndex'], array_column($this->events, 'operation'));
            $this->assertSame(['success', 'success', 'success'], array_column($this->events, 'transport_outcome'));
            $this->assertSame([true, false, true], array_column($this->events, 'write_confirmed'));
            $this->assertSame(['success', 'failure', 'success'], array_column($this->events, 'outcome'));
            $this->assertSame('invalid_response', $this->events[1]['error_type']);
            $this->assertSame(200, $this->events[1]['status']);
            $this->assertSame(1, $this->events[1]['attempts']);
            $this->assertArrayNotHasKey('bulk_succeeded', $this->events[1]);
            $this->assertArrayNotHasKey('bulk_failed', $this->events[1]);
            $this->assertStringNotContainsString('private-value', json_encode($this->events, JSON_THROW_ON_ERROR));
        } finally {
            Telemetry::register($client, $previous);
            if ($indices->exists($index)) {
                $indices->delete($index);
            }
        }
    }

    public function test_bulk_events_match_each_batch_including_missing_deletes_and_create_conflicts(): void
    {
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $bulk = $this->app->make(BulkManager::class);
        $index = 'lowell_esqb_test_metrics_' . bin2hex(random_bytes(6));
        $previous = Telemetry::forClient($client);
        $indices->create($index, ['settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0]]);
        try {
            Telemetry::register($client, ['observer' => function (array $event) {
                if ($event['type'] === 'request' && $event['operation'] === 'bulk') {
                    $this->events[] = $event;
                }
            }]);
            $document = ['id' => 'private-id', 'document' => ['sku' => 'private-value']];
            $results = [
                $bulk->indexMany($index, [$document]),
                ...iterator_to_array($bulk->executeBatches($index, [
                    ['action' => 'create'] + $document,
                    ['action' => 'delete', 'id' => 'private-missing'],
                    ['action' => 'delete', 'id' => 'private-id'],
                    ['action' => 'delete', 'id' => 'private-missing'],
                    ['action' => 'delete', 'id' => 'private-missing'],
                ], chunkSize: 2)),
            ];
            $this->assertSame(404, $results[3]['items'][0]['delete']['status']);
            $this->assertSame([200, 200, 200, 200], array_column($this->events, 'status'));
            $this->assertSame(array_fill(0, 4, 'success'), array_column($this->events, 'transport_outcome'));
            $this->assertSame([true, false, false, false], array_column($this->events, 'write_confirmed'));
            $this->assertSame(['success', 'failure', 'partial', 'failure'], array_column($this->events, 'outcome'));
            $this->assertSame(array_column($results, 'succeeded'), array_column($this->events, 'bulk_succeeded'));
            $this->assertSame(array_column($results, 'failed'), array_column($this->events, 'bulk_failed'));
            $this->assertSame([
                [], ['conflict' => 1, 'not_found' => 1], ['not_found' => 1], ['not_found' => 1],
            ], array_column($this->events, 'bulk_failure_types'));
            $events = json_encode($this->events, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString($index, $events);
            $this->assertStringNotContainsString('private-', $events);
        } finally {
            Telemetry::register($client, $previous);
            $indices->delete($index);
        }
    }

    public function test_real_shard_failure_is_recorded_and_not_cached_even_when_http_succeeds(): void
    {
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $prefix = 'lowell_esqb_test_fault_' . bin2hex(random_bytes(6));
        $created = [];
        try {
            // 同一精确查询在 keyword 分片命中，在 integer 分片触发数字解析错误。
            foreach (['keyword' => 'not-a-number', 'integer' => 42] as $type => $value) {
                $index = $prefix . '_' . $type;
                $indices->create($index, [
                    'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
                    'mappings' => ['properties' => ['sku' => ['type' => $type]]],
                ]);
                $created[] = $index;
                $client->index(['index' => $index, 'refresh' => true, 'body' => ['sku' => $value]]);
            }
            Telemetry::register($client, ['observer' => function (array $event) {
                if ($event['type'] === 'request' && $event['operation'] === 'search') {
                    $this->events[] = $event;
                }
            }]);
            $query = new class($client, implode(',', $created), ['skip_bootstrap' => true]) extends QueryBuilder {
                protected function buildParams(bool $count = false): array
                {
                    return ['allow_partial_search_results' => true] + parent::buildParams($count);
                }
            };
            $query->withCache()->where('sku', 'term', 'not-a-number');
            for ($i = 0; $i < 2; $i++) {
                try {
                    $query->get();
                    $this->fail('Partial results must not be returned or served from cache.');
                } catch (UnexpectedValueException $expected) {
                    $this->assertCount($i + 1, $this->events);
                    $this->assertSame(200, $this->events[$i]['status']);
                    $this->assertSame('partial', $this->events[$i]['outcome']);
                    $this->assertSame('partial_response', $this->events[$i]['error_type']);
                    $this->assertSame(1, $this->events[$i]['failed_shards']);
                }
            }
            $this->assertStringNotContainsString('not-a-number', json_encode($this->events));
        } finally {
            foreach ($created as $index) {
                $indices->delete($index);
            }
        }
    }

    #[TestWith([401, 'authentication'])]
    #[TestWith([429, 'rate_limited'])]
    public function test_gateway_errors_are_classified_without_leaking_error_payloads(int $status, string $error): void
    {
        $client = $this->client(2, 0, ['retries' => 1], $status);
        $this->mustFail(fn () => $client->info());
        $this->assertSame([$status], $this->statuses());
        $this->assertSame($status, $this->event('info', 1, $error)['status']);
        $this->assertStringNotContainsString('private-gateway-details', json_encode($this->events));
    }
}
