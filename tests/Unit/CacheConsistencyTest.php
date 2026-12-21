<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class CacheConsistencyTest extends TestCase
{
    private function query(FakeEsClient $client): QueryBuilder
    {
        return (new class($client, 'catalog', [
            'skip_bootstrap' => true, 'cache_enabled' => true, 'cache_retry_max' => 1, 'cache_retry_delay' => 1,
        ]) extends QueryBuilder {
            public function key(bool $page = false): string
            {
                return $page ? $this->getPaginateCacheKey(1, 5) : $this->generateCacheKey();
            }
        })->take(5);
    }

    private function source(): FakeEsClient
    {
        return new class extends FakeEsClient {
            public array $flags = [];
            public array $countFlags = [];
            public string $id = '1';
            public bool $invalidate = false;

            public function search(array $params): array
            {
                parent::search($params);
                if ($this->invalidate) {
                    QueryBuilder::clearIndexCache('catalog');
                }
                return $this->flags + ['hits' => ['total' => ['value' => 1], 'hits' => [['_id' => $this->id]]]];
            }

            public function count(array $params): array
            {
                parent::count($params);
                return $this->countFlags + ['count' => 1];
            }
        };
    }

    #[TestWith([['timed_out' => true]])]
    #[TestWith([['_shards' => ['failed' => 1]]])]
    #[TestWith([['_clusters' => ['partial' => 1]]])]
    #[TestWith([['terminated_early' => true]])]
    #[TestWith([['hits' => []]])]
    #[TestWith([['hits' => ['hits' => [['_source' => ['num' => 9]]]]]])]
    public function test_incomplete_search_never_reaches_any_cache(array $flags): void
    {
        $client = $this->source();
        $client->flags = $flags;
        $query = $this->query($client)->cacheFullResult();
        foreach ([fn () => (clone $query)->withCache(false)->get(), fn () => $query->get(),
            fn () => $query->paginate(5, 1)] as $read) {
            try {
                $read();
                $this->fail('Expected incomplete response to fail.');
            } catch (RuntimeException $e) {
                $this->assertInstanceOf(UnexpectedValueException::class, $e->getPrevious() ?? $e);
            }
        }
        $client->flags = [];
        $client->id = '2';
        $this->assertSame('2', $query->get()->first()['_id']);
        $this->assertSame('2', $query->paginate(5, 1)->items()[0]['_id']);
        $this->assertSame('2', (clone $query)->take(1)->get()->first()['_id']);
        $this->assertCount(5, array_filter($client->calls, fn ($call) => $call['method'] === 'search'));
    }

    public function test_partial_counts_cannot_poison_pagination_or_aggregations(): void
    {
        $client = $this->source();
        $query = $this->query($client);
        $client->countFlags = $client->flags = ['_shards' => ['failed' => 1]];
        foreach ([fn () => $query->count(), fn () => $query->paginate(5, 1),
            fn () => (clone $query)->distinct('sku')->count(), fn () => (clone $query)->count('sku')] as $read) {
            try {
                $read();
                $this->fail('Partial results must be rejected.');
            } catch (RuntimeException $e) {
                $this->assertInstanceOf(UnexpectedValueException::class, $e->getPrevious() ?? $e);
            }
        }
        $client->countFlags = $client->flags = [];
        $this->assertSame(1, $query->paginate(5, 1)->total());
    }

    public function test_missing_count_and_partial_aggregations_never_degrade_to_zero(): void
    {
        $client = new class extends FakeEsClient {
            public function count(array $params): array
            {
                return [];
            }
        };
        $query = new QueryBuilder($client, 'catalog', ['skip_bootstrap' => true, 'throw_exceptions' => false]);
        foreach ([fn () => $query->count(), fn () => (clone $query)->distinct('sku')->count()] as $count) {
            try {
                $count();
                $this->fail('Missing count or cardinality must not become zero.');
            } catch (UnexpectedValueException $e) {
                $this->assertStringContainsString('count', $e->getMessage());
            }
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_lock_timeout_reads_es_without_filling_or_releasing_the_owners_entry(bool $page): void
    {
        $client = $this->source();
        $query = $this->query($client);
        $key = $query->key($page);
        $owner = Cache::lock('lock:' . $key, 30);
        $this->assertTrue($owner->get());
        $read = fn () => $page ? $query->paginate(5, 1)->items()[0] : $query->get()->first();
        $this->assertSame('1', $read()['_id']);
        $this->assertFalse(Cache::has($key));
        $this->assertTrue($owner->isOwnedByCurrentProcess());
        $client->flags = ['timed_out' => true];
        try {
            $read();
            $this->fail('The fallback path also checks response completeness.');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(UnexpectedValueException::class, $e->getPrevious() ?? $e);
        }
        $this->assertTrue($owner->release());
        $client->flags = [];
        $client->id = '2';
        $this->assertSame('2', $read()['_id']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_in_flight_query_cannot_repopulate_a_new_version(bool $page): void
    {
        $client = $this->source();
        $query = $this->query($client);
        $client->invalidate = true;
        $read = fn () => $page ? $query->paginate(5, 1)->items()[0] : $query->get()->first();
        $this->assertSame('1', $read()['_id']);
        $client->invalidate = false;
        $client->id = '2';
        $this->assertSame('2', $read()['_id']);
        $client->id = '3';
        $this->assertSame('2', $read()['_id']);
    }

    public function test_mutating_a_returned_collection_does_not_modify_cached_results(): void
    {
        $query = $this->query($client = $this->source());
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('1', $query->get()->pop()['_id']);
            $this->assertSame('1', $query->paginate(5, 1)->getCollection()->pop()['_id']);
        }
        $this->assertSame(['search', 'count', 'search'], array_column($client->calls, 'method'));
    }

    public function test_recheck_after_lock_avoids_a_second_search(): void
    {
        $store = new class extends ArrayStore {
            public function lock($name, $seconds = 0, $owner = null)
            {
                // 前一个持有者在当前请求首次读空之后已经完成回填。
                $this->put(substr($name, strlen('lock:')), collect([['_id' => 'new']]), 60);
                return parent::lock($name, $seconds, $owner);
            }
        };
        Cache::swap(new Repository($store));
        $query = $this->query($client = $this->source());
        $this->assertSame('new', $query->get()->first()['_id']);
        $this->assertSame([], $client->calls);
    }

    #[TestWith(['version'])]
    #[TestWith(['read'])]
    #[TestWith(['write'])]
    #[TestWith(['lock'])]
    public function test_cache_failure_falls_back_without_replaying_search_or_serving_an_old_version(string $fault): void
    {
        $store = new class extends ArrayStore {
            public string $fault = '';

            public function get($key)
            {
                if ($this->fault === (str_starts_with($key, 'es_index_cache_version:') ? 'version' : 'read')) {
                    throw new RuntimeException('Cache read failed.');
                }
                return parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                if ($this->fault === 'write') {
                    throw new RuntimeException('Cache write failed.');
                }
                return parent::put($key, $value, $seconds);
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                if ($this->fault === 'lock') {
                    throw new RuntimeException('Cache lock failed.');
                }
                return parent::lock($name, $seconds, $owner);
            }
        };
        Cache::swap(new Repository($store));
        $query = $this->query($client = $this->source());
        $query->get();
        $query->paginate(5, 1);
        QueryBuilder::clearIndexCache('catalog');
        $client->calls = [];
        $client->id = '2';
        $store->fault = $fault;
        $this->assertSame('2', $query->get()->first()['_id']);
        $this->assertSame('2', $query->paginate(5, 1)->items()[0]['_id']);
        $this->assertSame(['search', 'count', 'search'], array_column($client->calls, 'method'));
    }
}
