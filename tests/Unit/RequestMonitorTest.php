<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Fiber;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\TelemetryObserver;
use Lowell\EsQueryBuilder\Observability\FailureClassifier;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\RequestTimeoutException;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

final class RequestMonitorTest extends TestCase
{
    private float $time = 0;
    private array $events = [];

    private function monitor(array $config = []): RequestMonitor
    {
        return new RequestMonitor($config + [
            'observability' => ['observer' => function (array $event) {
                $this->events[] = $event;
            }],
        ], fn () => $this->time);
    }

    #[TestWith(['connect_timeout', 0])]
    #[TestWith(['request_timeout', '0.0009'])]
    #[TestWith(['total_timeout', -1])]
    #[TestWith(['probe_timeout', false])]
    #[TestWith(['probe_timeout', '1s'])]
    #[TestWith(['request_timeout', '1e500'])]
    #[TestWith(['total_timeout', 2147484])]
    #[TestWith(['observability', 'yes'])]
    #[TestWith(['observability', ['slow_ms' => -1]])]
    #[TestWith(['observability', ['enabled' => 'flase']])]
    #[TestWith(['observability', ['observer' => 'not_a_callback']])]
    #[TestWith(['observability', ['logger' => []]])]
    public function test_invalid_options_fail_before_building_the_client(string $key, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        EsClientFactory::fromConfig([$key => $value]);
    }

    public function test_observer_binding_is_optional_and_explicit_false_disables_it(): void
    {
        $observer = new class implements TelemetryObserver {
            public array $events = [];

            public function __invoke(array $event): void
            {
                $this->events[] = $event;
            }
        };
        $this->app->instance(TelemetryObserver::class, $observer);
        $client = $this->app->make(EsClientInterface::class);
        Telemetry::forClient($client)->signal('cache.get', 'hit');
        $this->assertSame([['type' => 'cache', 'operation' => 'cache.get', 'outcome' => 'hit']], $observer->events);
        $disabled = $this->monitor(['observability' => ['enabled' => 'false', 'observer' => $observer]]);
        $this->assertFalse($disabled->telemetry->enabled());
        $this->assertFalse((new RequestMonitor())->telemetry->enabled());
        $disabled->run('info', fn () => []);
        $this->assertCount(1, $observer->events);
    }

    public function test_disabled_telemetry_does_not_construct_the_observer(): void
    {
        $this->app['config']->set('elasticsearch.client.observability.enabled', false);
        $this->app->singleton(TelemetryObserver::class, fn () => $this->fail('Unexpected observer resolution.'));
        $this->assertFalse(Telemetry::forClient($this->app->make(EsClientInterface::class))->enabled());
    }

    public function test_deadline_exhaustion_does_not_record_an_unsent_attempt_or_affect_the_next_request(): void
    {
        $monitor = $this->monitor(['total_timeout' => '0.75']);
        try {
            $monitor->run('search', function () use ($monitor) {
                $this->assertSame(0.75, $monitor->beginAttempt()['timeout']);
                $this->time = 0.749;
                $monitor->endAttempt(null, new RuntimeException(), 28);
                $monitor->beginAttempt();
                return [];
            });
            $this->fail('The last attempt used its remaining budget.');
        } catch (RequestTimeoutException) {
            $this->assertSame(1, $this->events[0]['attempts']);
            $this->assertTrue($this->events[0]['budget_exhausted']);
            $this->assertSame('timeout', $this->events[0]['error_type']);
        }
        $monitor->run('count', function () use ($monitor) {
            $this->assertSame(0.75, $monitor->beginAttempt()['timeout']);
            $monitor->endAttempt(200);
            return ['count' => 1];
        });
        $this->assertFalse($this->events[1]['budget_exhausted']);
        $this->assertSame(1, $this->events[1]['attempts']);
        $this->assertNull($this->events[1]['retry_reason']);
    }

    public function test_only_the_timeout_that_consumed_the_remaining_budget_prevents_retries(): void
    {
        $monitor = $this->monitor(['connect_timeout' => 0.1, 'request_timeout' => 1, 'total_timeout' => 0.75]);
        try {
            $monitor->run('info', function () use ($monitor) {
                $this->assertSame(0.1, $monitor->beginAttempt()['connect_timeout']);
                $this->time = 0.1;
                $monitor->endAttempt(null, null, 28, sent: false);
                $this->assertSame(0.2, $monitor->beginAttempt(['timeout' => 0.2])['timeout']);
                $this->time = 0.3;
                $monitor->endAttempt(null, null, 28, sent: true);
                $this->assertSame(0.45, $monitor->beginAttempt()['timeout']);
                $this->time = 0.74;
                $monitor->endAttempt(null, null, 28, sent: true);
                $monitor->beginAttempt();
                return [];
            });
            $this->fail('A timeout at the remaining budget must stop retries.');
        } catch (RequestTimeoutException) {
            $this->assertSame(3, $this->events[0]['attempts']);
            $this->assertTrue($this->events[0]['budget_exhausted']);
        }
    }

    public function test_metadata_index_names_cannot_be_misread_as_errors(): void
    {
        $monitor = $this->monitor();
        foreach (['getIndex', 'getMapping', 'getSettings', 'getAlias'] as $operation) {
            $monitor->run($operation, fn () => ['error' => [], 'timed_out' => ['mappings' => []]]);
        }
        $this->assertSame(array_fill(0, 4, 'success'), array_column($this->events, 'outcome'));
    }

    public function test_nested_and_interleaved_operations_keep_independent_deadlines(): void
    {
        $monitor = $this->monitor(['request_timeout' => 5, 'total_timeout' => 2]);
        $fiber = new Fiber(function () use ($monitor) {
            $monitor->run('search', function () use ($monitor) {
                $monitor->beginAttempt();
                Fiber::suspend();
                $monitor->endAttempt(200);
                return ['took' => 123, '_shards' => ['failed' => 0]];
            });
        });
        $fiber->start();
        $this->time = 1;
        $monitor->run('get', function () use ($fiber, $monitor) {
            $this->assertSame(2.0, $monitor->beginAttempt()['timeout']);
            $monitor->endAttempt(503);
            $fiber->resume();
            $monitor->run('info', function () use ($monitor) {
                $monitor->beginAttempt();
                $monitor->endAttempt(200);
                return [];
            });
            $this->time = 1.75;
            $this->assertSame(1.25, $monitor->beginAttempt()['timeout']);
            $monitor->endAttempt(200);
            return [];
        });
        $this->assertSame(['search', 'info', 'get'], array_column($this->events, 'operation'));
        $this->assertSame([1, 1, 2], array_column($this->events, 'attempts'));
        $this->assertSame([1000.0, 0.0, 750.0], array_column($this->events, 'duration_ms'));
        $this->assertSame([true, false, false], array_column($this->events, 'slow'));
        $this->assertSame('server', $this->events[2]['retry_reason']);
    }

    public function test_log_and_observer_failures_never_replay_writes_or_change_exceptions(): void
    {
        $logger = new class extends AbstractLogger {
            public array $calls = [];
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->calls[] = [$level, $message, $context];
                throw new RuntimeException('logger offline');
            }
        };
        $raw = new class {
            public int $writes = 0;
            public Throwable $failure;
            public function index(array $params): array
            {
                ++$this->writes;
                return ['_id' => 'private-id', 'result' => 'created'];
            }

            public function search(array $params): never
            {
                throw $this->failure = new RuntimeException('private-message', 403);
            }
        };
        $monitor = $this->monitor(['observability' => [
            'logger' => $logger,
            'observer' => function (array $event) use (&$monitor) {
                $this->events[] = $event;
                $monitor->run('info', fn () => []);
                throw new RuntimeException('observer offline');
            },
        ]]);
        $adapter = new Elasticsearch8Adapter($raw, $monitor);
        $this->assertSame('created', $adapter->index(['body' => ['private-field' => 'private-value']])['result']);
        try {
            $adapter->search(['index' => 'private-index']);
            $this->fail('A failed search must remain failed.');
        } catch (RuntimeException $error) {
            $this->assertSame($raw->failure, $error);
        }
        $this->assertSame(1, $raw->writes);
        $this->assertSame(['info', 'warning'], array_column($logger->calls, 0));
        $this->assertSame(['index', 'search'], array_column($this->events, 'operation'));
        $this->assertSame('authorization', $this->events[1]['error_type']);
        $this->assertStringNotContainsString('private-', json_encode([$this->events, $logger->calls], JSON_THROW_ON_ERROR));
    }

    #[TestWith([['timed_out' => true], 'partial', 'timeout'])]
    #[TestWith([['_shards' => ['failed' => 3]], 'partial', 'partial_response'])]
    #[TestWith([['_clusters' => ['skipped' => 1]], 'partial', 'partial_response'])]
    #[TestWith([['errors' => true, 'items' => [['private-data']]], 'partial', 'partial_response'])]
    #[TestWith([['failures' => [['private-error']]], 'partial', 'partial_response'])]
    #[TestWith([['acknowledged' => false], 'failure', 'server'])]
    #[TestWith([['took' => 0], 'failure', 'invalid_response'])]
    public function test_http_success_can_still_report_partial_or_failed_results(array $body, string $outcome, ?string $type): void
    {
        $monitor = $this->monitor();
        $result = $monitor->run('bulk', function () use ($monitor, $body) {
            $monitor->beginAttempt();
            $monitor->endAttempt(200);
            return $body;
        });
        $this->assertSame($body, $result);
        $this->assertSame($outcome, $this->events[0]['outcome']);
        $this->assertSame($type, $this->events[0]['error_type']);
        $this->assertSame($body['took'] ?? null, $this->events[0]['took_ms']);
        $this->assertSame($body['_shards']['failed'] ?? null, $this->events[0]['failed_shards']);
        $this->assertStringNotContainsString('private-', json_encode($this->events, JSON_THROW_ON_ERROR));
    }

    public function test_failure_classification_ignores_exception_text(): void
    {
        foreach ([401 => 'authentication', 403 => 'authorization', 404 => 'not_found', 408 => 'timeout',
            409 => 'conflict', 429 => 'rate_limited', 502 => 'server', 504 => 'timeout'] as $status => $expected) {
            $this->assertSame($expected, FailureClassifier::classify(new RuntimeException('sensitive', $status)));
        }
        $this->assertSame('tls', FailureClassifier::classify(new RuntimeException(), 60));
        $this->assertSame('unknown', FailureClassifier::classify(new RuntimeException('timeout 401')));
    }

    public function test_node_pool_exhaustion_is_a_connection_failure_unless_the_cause_is_more_specific(): void
    {
        $exception = class_exists(\Elastic\Transport\Exception\NoNodeAvailableException::class)
            ? \Elastic\Transport\Exception\NoNodeAvailableException::class
            : \Elasticsearch\Common\Exceptions\NoNodesAvailableException::class;
        $failure = new $exception('private-node');
        $this->assertSame('connection', FailureClassifier::classify($failure));
        $this->assertSame('connection', FailureClassifier::classify(new RuntimeException('', 0, $failure)));
        $this->assertSame('connection', FailureClassifier::classify(new $exception('', 0, new RuntimeException())));
        $this->assertSame('timeout', FailureClassifier::classify(new $exception('', 0, new RequestTimeoutException())));
        $this->assertSame('authentication', FailureClassifier::classify(new $exception('', 0, new RuntimeException('', 401))));
        $tls = new \GuzzleHttp\Exception\ConnectException(
            '', new \GuzzleHttp\Psr7\Request('GET', '/'), null, ['errno' => 60],
        );
        $this->assertSame('tls', FailureClassifier::classify(new $exception('', 0, $tls)));
        if (class_exists(\Elasticsearch\Common\Exceptions\Curl\OperationTimeoutException::class)) {
            foreach ([
                \Elasticsearch\Common\Exceptions\Curl\CouldNotResolveHostException::class => 'connection',
                \Elasticsearch\Common\Exceptions\Curl\CouldNotConnectToHost::class => 'connection',
                \Elasticsearch\Common\Exceptions\Curl\OperationTimeoutException::class => 'timeout',
            ] as $class => $expected) {
                $this->assertSame($expected, FailureClassifier::classify(new $class()));
                $this->assertSame($expected, FailureClassifier::classify(new $exception('', 0, new $class())));
            }
        }
    }

    public function test_bulk_counts_status_and_error_independently_of_the_http_status_and_errors_flag(): void
    {
        $monitor = $this->monitor();
        $missing = ['delete' => ['status' => 404, 'result' => 'not_found', '_id' => 'private-id']];
        $created = ['index' => ['status' => 201, '_id' => 'private-id', '_index' => 'private-index', 'result' => 'created']];
        $conflict = ['create' => ['status' => 409, 'error' => ['type' => 'private-error']]];
        $invalid = ['update' => ['status' => 200, 'error' => 'private-message']];
        foreach ([
            [false, [$missing]],
            [false, [$created, $missing]],
            [true, [$created, $conflict, $conflict, $invalid]],
            [false, [$created]],
        ] as [$errors, $items]) {
            $body = ['errors' => $errors, 'items' => $items, 'took' => 2];
            $result = $monitor->run('bulk', function () use ($monitor, $body) {
                $monitor->beginAttempt();
                $monitor->endAttempt(200);
                return $body;
            });
            $this->assertSame($body, $result);
        }
        $this->assertSame([200, 200, 200, 200], array_column($this->events, 'status'));
        $this->assertSame(['failure', 'partial', 'partial', 'success'], array_column($this->events, 'outcome'));
        $this->assertSame(['not_found', 'partial_response', 'partial_response', null], array_column($this->events, 'error_type'));
        $this->assertSame([0, 1, 1, 1], array_column($this->events, 'bulk_succeeded'));
        $this->assertSame([1, 1, 3, 0], array_column($this->events, 'bulk_failed'));
        $this->assertSame([
            ['not_found' => 1], ['not_found' => 1], ['conflict' => 2, 'invalid_response' => 1], [],
        ], array_column($this->events, 'bulk_failure_types'));
        $this->assertStringNotContainsString('private-', json_encode($this->events, JSON_THROW_ON_ERROR));
    }

    public function test_unreadable_items_or_missing_response_do_not_invent_bulk_counts(): void
    {
        $monitor = $this->monitor();
        $monitor->run('bulk', fn () => ['errors' => false, 'items' => [['delete' => ['status' => 404]], []]]);
        $this->assertSame('failure', $this->events[0]['outcome']);
        $this->assertSame('invalid_response', $this->events[0]['error_type']);
        $failure = new RequestTimeoutException();
        try {
            $monitor->run('bulk', fn () => throw $failure);
        } catch (RequestTimeoutException $error) {
            $this->assertSame($failure, $error);
        }
        $monitor->run('getMapping', fn () => ['items' => ['delete' => ['status' => 404]]]);
        $this->assertSame(['failure', 'failure', 'success'], array_column($this->events, 'outcome'));
        foreach (['bulk_succeeded', 'bulk_failed', 'bulk_failure_types'] as $metric) {
            $this->assertSame([], array_column($this->events, $metric));
        }
    }
}
