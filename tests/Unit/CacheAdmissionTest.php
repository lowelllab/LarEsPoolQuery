<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class CacheAdmissionTest extends TestCase
{
    private FakeEsClient $client;
    private Repository $cache;
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = new FakeEsClient([], ['hits' => [
            'total' => ['value' => 2, 'relation' => 'eq'],
            'hits' => [
                ['_id' => 'a', '_source' => ['title' => '敏感字段']],
                ['_id' => 'b', '_source' => ['title' => 'second']],
            ],
        ]], 2);
        ClientCache::register($this->client, $this->cache = new Repository(new ArrayStore()));
        Telemetry::register($this->client, ['observer' => function (array $event) {
            $this->events[] = $event;
        }]);
    }

    private function cacheQuery(array $options = []): QueryBuilder
    {
        return new QueryBuilder($this->client, 'private-index', $options + [
            'skip_bootstrap' => true, 'cache_enabled' => true, 'cache_prefix' => 'private-key-',
        ]);
    }

    #[TestWith(['cache_max_rows', '-1'])]
    #[TestWith(['cache_max_bytes', '1.5'])]
    #[TestWith(['cache_max_rows', false])]
    #[TestWith(['cache_max_bytes', []])]
    public function test_invalid_limit_fails_before_search(string $name, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($name);
        $this->cacheQuery([$name => $value]);
    }

    public function test_bounds_are_inclusive_and_separate_stricter_readers_from_a_warm_entry(): void
    {
        $rows = $this->cacheQuery()->get()->all();
        $bytes = strlen(serialize(['items' => $rows]));
        $exact = ['cache_max_rows' => '2', 'cache_max_bytes' => (string) $bytes];
        $this->assertSame($rows, $this->cacheQuery($exact)->get()->all());
        $this->assertSame($rows, $this->cacheQuery(['cache_max_rows' => 2, 'cache_max_bytes' => $bytes])->get()->all());
        $this->assertSame(['miss', 'miss', 'hit'], array_column($this->events, 'outcome'));
        $this->assertSame([$bytes, $bytes, $bytes], array_column($this->events, 'payload_bytes'));
        $this->assertSame([2, 2, 2], array_column($this->events, 'payload_rows'));
        $this->assertGreaterThanOrEqual(0.0, $this->events[2]['read_ms']);
        foreach (['max_bytes' => $bytes - 1, 'max_rows' => 1] as $reason => $limit) {
            $this->events = [];
            $query = $this->cacheQuery(['cache_' . $reason => $limit] + $exact);
            $this->assertSame($rows, $query->get()->all());
            $this->assertSame($rows, $query->get()->all());
            $this->assertSame(['bypass', 'bypass'], array_column($this->events, 'outcome'));
            $this->assertSame([$reason, $reason], array_column($this->events, 'reason'));
            $this->assertSame([2, 2], array_column($this->events, 'payload_rows'));
            if ($reason === 'max_rows') {
                $this->assertArrayNotHasKey('payload_bytes', $this->events[0]);
            }
        }
        $this->assertSame($rows, $this->cacheQuery()->get()->all());
        $this->assertSame('hit', $this->events[2]['outcome']);
        $this->assertSame(array_fill(0, 6, 'search'), array_column($this->client->calls, 'method'));
        foreach (['private-index', 'private-key-', '敏感字段', 'second'] as $secret) {
            $this->assertStringNotContainsString($secret, serialize($this->events));
        }
    }

    public function test_full_result_hit_and_lock_retry_measure_original_payload_before_slicing(): void
    {
        $query = $this->cacheQuery(['cache_max_rows' => 2])->cacheFullResult();
        $rows = $query->get()->all();
        $this->assertSame(['b'], $query->skip(1)->take(1)->get()->pluck('_id')->all());
        $this->assertSame(['miss', 'hit'], array_column($this->events, 'outcome'));
        $this->assertSame(2, $this->events[1]['payload_rows']);
        $this->assertSame($this->events[0]['payload_bytes'], $this->events[1]['payload_bytes']);
        $this->cache->put('full', ['items' => $rows], 60);
        $signals = [];
        $manager = new QueryCacheManager('window', 'full',
            static function (bool $page, string $outcome, array $metrics) use (&$signals) {
                $signals[$outcome] = $metrics;
            }, $this->cache, measure: true);
        $this->assertSame(['a'], $manager->retry(fn (Collection $c) => $c->take(1), 1, 0)->pluck('_id')->all());
        $this->assertSame(1, $signals['wait']['wait_attempts']);
        $this->assertSame(2, $signals['hit']['payload_rows']);
        $this->assertSame($this->events[0]['payload_bytes'], $signals['hit']['payload_bytes']);
        $this->assertArrayHasKey('read_ms', $signals['hit']);
    }

    public function test_page_limits_include_metadata_and_do_not_change_totals(): void
    {
        $page = $this->cacheQuery()->paginate(2, 1);
        $size = $this->events[0]['payload_bytes'];
        $this->assertGreaterThan(strlen(serialize(['items' => $page->items()])), $size);
        foreach ([
            [['cache_max_rows' => 0], ['bypass', 'bypass']],
            [['cache_max_bytes' => $size - 1], ['bypass', 'bypass']],
            [['cache_max_bytes' => $size], ['miss', 'hit']],
        ] as [$options, $outcomes]) {
            $this->events = [];
            $query = $this->cacheQuery($options);
            for ($i = 0; $i < 2; ++$i) {
                $again = $query->paginate(2, 1);
                $this->assertSame($page->items(), $again->items());
                $this->assertSame(2, $again->total());
            }
            $this->assertSame(['cache.paginate', 'cache.paginate'], array_column($this->events, 'operation'));
            $this->assertSame($outcomes, array_column($this->events, 'outcome'));
        }
    }

    public function test_disabled_metrics_do_not_disable_byte_limit_or_cache_unsafe_values(): void
    {
        Telemetry::register($this->client, []);
        $query = $this->cacheQuery(['cache_max_bytes' => 1]);
        $this->assertSame($query->get()->all(), $query->get()->all());
        $this->assertCount(2, $this->client->calls);
        $value = new class {
            public bool $called = false;
            public function __serialize(): array
            {
                $this->called = true;
                return [];
            }
        };
        $manager = new QueryCacheManager('unsafe', cache: $this->cache, maxBytes: 1024, measure: true);
        $manager->remember(60, 10, fn () => [new Collection([['value' => $value]]), false], fn () => null, fn ($rows) => $rows);
        $this->assertFalse($value->called);
        $this->assertNull($this->cache->get('unsafe'));
    }
}
