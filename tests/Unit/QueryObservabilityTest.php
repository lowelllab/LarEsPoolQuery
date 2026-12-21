<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use RuntimeException;

final class QueryObservabilityTest extends TestCase
{
    private array $events = [];

    private function capture(FakeEsClient $client, bool $fail = false): AbstractLogger
    {
        Telemetry::register($client, ['observer' => function (array $event) use ($fail) {
            $this->events[] = $event;
            if ($fail) {
                throw new RuntimeException('Unavailable observer.');
            }
        }]);
        $logger = new class($fail) extends AbstractLogger {
            public array $records = [];

            public function __construct(private bool $fail)
            {
            }

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = compact('level', 'message', 'context');
                if ($this->fail) {
                    throw new RuntimeException('Unavailable logger.');
                }
            }
        };
        Log::swap($logger);
        return $logger;
    }

    public function test_debug_logs_only_request_shape_including_custom_params_and_cache_events(): void
    {
        $client = new class extends FakeEsClient {
            public function info(): array
            {
                return ['version' => ['number' => '8.12.2-sensitive-version']];
            }
        };
        $logger = $this->capture($client);
        $query = new class($client, 'sensitive-index', [
            'log_queries' => true, 'cache_enabled' => true,
            'cache_prefix' => 'sensitive-prefix', 'cache_scope' => 'sensitive-user',
            'expected_version' => '8.11.0-sensitive-expected',
        ]) extends QueryBuilder {
            protected function buildParams(bool $count = false)
            {
                return parent::buildParams($count) + ['routing' => 'sensitive-routing'];
            }
        };
        $query->where('sensitive-field', 'term', 'sensitive-value')
            ->select('sensitive-field as sensitive-alias')->addScriptField('sensitive-script', 'sensitive-source')
            ->orderBy('sensitive-order')->searchAfter(['sensitive-cursor'])->take(5);
        $query->get();
        $query->get();
        $query->paginate(5, 2);
        $query->paginate(5, 2);

        $this->assertContains('ES version mismatch', array_column($logger->records, 'message'));
        $this->assertContains('ES query dispatch', array_column($logger->records, 'message'));
        $this->assertContains(true, array_column(array_column($logger->records, 'context'), 'has_search_after'));
        $this->assertStringNotContainsString('sensitive-', serialize([$logger->records, $this->events]));
        $this->assertSame(['cache.get', 'cache.get', 'cache.paginate', 'cache.paginate'],
            array_column($this->events, 'operation'));
        $this->assertSame(['miss', 'hit', 'miss', 'hit'], array_column($this->events, 'outcome'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_debug_does_not_serialize_request_extensions(bool $enabled): void
    {
        $logger = $this->capture($client = new FakeEsClient());
        $query = new class($client, 'test_index', ['skip_bootstrap' => true, 'log_queries' => $enabled]) extends QueryBuilder {
            protected function buildParams(bool $count = false)
            {
                return parent::buildParams($count) + ['extension' => new class implements \JsonSerializable {
                    public function jsonSerialize(): mixed
                    {
                        throw new RuntimeException('The logger must not serialize request data.');
                    }
                }];
            }
        };
        $query->get();
        $this->assertCount((int) $enabled, $logger->records);
        $this->assertSame([], $this->events);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_fallback_events_contain_only_operation_and_error_type_and_survive_logger_failures(bool $fail): void
    {
        $client = new class extends FakeEsClient {
            public bool $down = false;

            public function info(): array
            {
                if ($this->down) {
                    throw new RuntimeException('sensitive-credentials', 401);
                }
                return parent::info();
            }

            public function getMapping(array $params): array
            {
                if ($this->down) {
                    throw new RuntimeException('sensitive-body', 403);
                }
                return parent::getMapping($params);
            }

            public function count(array $params): array
            {
                throw new RuntimeException('sensitive-query', 429);
            }

            public function search(array $params): array
            {
                throw new RuntimeException('sensitive-tenant', 504);
            }
        };
        $logger = $this->capture($client, $fail);
        $query = new QueryBuilder($client, 'test_index', ['throw_exceptions' => false]);
        $client->down = true;
        $this->assertFalse($query->checkESHealth());
        $query->switchIndex('sensitive-index');
        $this->assertSame(0, $query->count());
        $this->assertCount(0, (clone $query)->aggregate('sum', 'sensitive-field', 'sum'));
        $this->assertSame(0, $query->paginate(2, 1)->total());
        $this->assertSame(0, $query->scrollPaginate(2)->total());

        $this->assertSame(['query.health', 'query.mapping', 'query.count', 'query.aggregate', 'query.paginate', 'query.scroll'],
            array_column($this->events, 'operation'));
        $this->assertSame(['authentication', 'authorization', 'rate_limited', 'timeout', 'rate_limited', 'timeout'],
            array_column($this->events, 'error_type'));
        $this->assertSame(array_fill(0, 6, 'fallback'), array_column($this->events, 'outcome'));
        $this->assertCount(6, $logger->records);
        $this->assertStringNotContainsString('sensitive-', serialize([$logger->records, $this->events]));
    }

    public function test_logger_cannot_mask_the_primary_query_error_or_report_it_as_a_fallback(): void
    {
        $client = new class extends FakeEsClient {
            public RuntimeException $error;
            public function count(array $params): array
            {
                throw $this->error;
            }
        };
        $client->error = new RuntimeException('sensitive-server-response', 500);
        $logger = $this->capture($client, true);
        try {
            (new QueryBuilder($client, 'test_index'))->count();
            $this->fail('Expected request failure.');
        } catch (RuntimeException $error) {
            $this->assertSame($client->error, $error->getPrevious());
        }
        $this->assertSame([], $this->events);
        $this->assertStringNotContainsString('sensitive-', serialize($logger->records));
    }

    public function test_clamped_window_reports_an_adjustment_without_leaking_index_or_losing_the_page(): void
    {
        $logger = $this->capture($client = new FakeEsClient(countValue: 32), true);
        $query = new QueryBuilder($client, 'sensitive-index', [
            'max_result_window' => 20, 'throw_exceptions' => false, 'skip_bootstrap' => true,
        ]);
        $page = $query->paginate(10, 3);

        $this->assertSame(3, $page->currentPage());
        $this->assertSame(32, $page->total());
        $this->assertSame([], $page->items());
        $this->assertNull($page->nextPageUrl());
        $this->assertSame(['count'], array_column($client->calls, 'method'));
        $this->assertSame(['query.paginate'], array_column($this->events, 'operation'));
        $this->assertSame(['clamped'], array_column($this->events, 'outcome'));
        $this->assertStringNotContainsString('sensitive-', serialize([$logger->records, $this->events]));
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function test_cache_lock_contention_reports_bounded_wait_and_hit_or_fallback(bool $page, bool $hit): void
    {
        $store = new class extends ArrayStore {
            public string $key = '';
            public mixed $payload = null;
            private int $reads = 0;

            public function get($key)
            {
                // 模拟另一持有者在此请求首次等待期间完成回填。
                if ($key === $this->key && ++$this->reads === 2) {
                    return $this->payload;
                }
                return parent::get($key);
            }
        };
        Cache::swap(new Repository($store));
        $logger = $this->capture($client = new FakeEsClient(), true);
        $query = new class($client, 'sensitive-index', [
            'cache_enabled' => true, 'cache_prefix' => 'sensitive-prefix', 'skip_bootstrap' => true,
            'cache_retry_max' => 2, 'cache_retry_delay' => 1,
        ]) extends QueryBuilder {
            public function key(bool $page): string
            {
                return $page ? $this->getPaginateCacheKey(1, 5) : $this->generateCacheKey();
            }
        };
        $store->key = $query->take(5)->key($page);
        if ($hit) {
            $store->payload = $page ? ['items' => [], 'page' => [0, null, null]] : ['items' => []];
        }
        $owner = Cache::lock('lock:' . $store->key, 30);
        $this->assertTrue($owner->get());
        try {
            $page ? $query->paginate(5, 1) : $query->get();
            $this->assertSame(['wait', $hit ? 'hit' : 'fallback'], array_column($this->events, 'outcome'));
            $this->assertSame(array_fill(0, 2, $page ? 'cache.paginate' : 'cache.get'), array_column($this->events, 'operation'));
            $this->assertSame($hit ? 1 : 2, $this->events[0]['wait_attempts']);
            $this->assertGreaterThan(0, $this->events[0]['wait_ms']);
            $this->assertSame($hit ? [] : ($page ? ['count', 'search'] : ['search']), array_column($client->calls, 'method'));
            $this->assertStringNotContainsString('sensitive-', serialize([$logger->records, $this->events]));
        } finally {
            $owner->release();
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_cache_read_fault_falls_back_once_but_a_write_fault_never_replays_the_search(bool $read): void
    {
        $store = new class($read) extends ArrayStore {
            public function __construct(private bool $read)
            {
                parent::__construct();
            }

            public function get($key)
            {
                if ($this->read) {
                    throw new RuntimeException('sensitive-cache-connection');
                }
                return parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                if (str_starts_with($key, 'es_index_cache_version:')) {
                    return parent::put($key, $value, $seconds);
                }
                throw new RuntimeException('sensitive-cache-connection');
            }
        };
        Cache::swap(new Repository($store));
        $logger = $this->capture($client = new FakeEsClient(), true);
        $query = new QueryBuilder($client, 'sensitive-index', ['cache_enabled' => true, 'skip_bootstrap' => true]);
        $query->get();
        $query->paginate(2, 1);
        $signals = $read ? ['error', 'fallback'] : ['miss', 'error'];
        $this->assertSame([...$signals, ...$signals], array_column($this->events, 'outcome'));
        $this->assertSame(['search', 'count', 'search'], array_column($client->calls, 'method'));
        $this->assertStringNotContainsString('sensitive-', serialize([$logger->records, $this->events]));
    }
}
