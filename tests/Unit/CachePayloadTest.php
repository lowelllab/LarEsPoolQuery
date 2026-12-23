<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Collection;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use stdClass;

final class CachePayloadTest extends TestCase
{
    private function source(): FakeEsClient
    {
        return new FakeEsClient([], ['hits' => [
            'total' => ['value' => 2, 'relation' => 'eq'],
            'hits' => [
                ['_id' => 'a', 'sort' => ['18446744073709551614'], '_source' => ['values' => [false, null, 0, '0', 1.0]]],
                ['_id' => 'b', 'sort' => ['18446744073709551615']],
            ],
        ]], 2);
    }

    public function test_strict_serialization_restores_collections_and_isolates_old_result_keys(): void
    {
        $client = $this->source();
        ClientCache::register($client, $cache = new Repository(new ArrayStore(true, false)));
        $query = (new QueryBuilder($client, 'test', ['skip_bootstrap' => true]))->withCache();
        $search = (new ReflectionMethod(QueryBuilder::class, 'preparedParams'))->invoke($query);
        $data = (new ReflectionMethod(QueryBuilder::class, 'cacheKeyData'))->invoke($query, ['search' => $search]);
        $key = new ReflectionMethod(QueryBuilder::class, 'queryCacheKey');
        $this->assertSame(9, $data['schema']);
        $cache->put($key->invoke($query, ['schema' => 8] + $data), ['items' => [['_id' => 'stale', 'price' => 123]]], 60);
        $cache->put($key->invoke($query, ['schema' => 7] + $data), collect([['_id' => 'stale']]), 60);
        $first = $query->get();
        $this->assertSame(['items' => $first->all()], $cache->get($key->invoke($query, $data)));
        $first->forget(0);
        $hit = $query->get();
        $this->assertInstanceOf(Collection::class, $hit);
        $this->assertSame(['a', 'b'], $hit->pluck('_id')->all());
        $this->assertSame([false, null, 0, '0', 1.0], $hit->first()['values']);
        $this->assertSame(['search'], array_column($client->calls, 'method'));
    }

    public function test_strict_serialization_supports_full_slices_and_cursor_boundaries(): void
    {
        $client = $this->source();
        ClientCache::register($client, new Repository(new ArrayStore(true, false)));
        $query = (new QueryBuilder($client, 'test', ['skip_bootstrap' => true]))->orderBy('seq')->withCache();
        $all = (clone $query)->cacheFullResult()->take(2)->get();
        $all->pop();
        $slice = (clone $query)->skip(1)->take(1)->get();
        $this->assertSame(['b'], $slice->pluck('_id')->all());
        for ($i = 0; $i < 2; ++$i) {
            $page = $query->cursorPaginate(1, 1);
            $this->assertSame(2, $page->total());
            $this->assertSame('a', $page->items()[0]['_id']);
            $this->assertSame(['18446744073709551614'], $page->last_sort);
            $this->assertTrue($page->hasMorePages());
        }
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));
    }

    #[TestWith([['items' => null], false])]
    #[TestWith([['items' => [], 'page' => [0, false, null]], false])]
    #[TestWith([['items' => []], true])]
    #[TestWith([['items' => [], 'page' => [0, true]], true])]
    #[TestWith([['items' => [], 'page' => [-1, false, null]], true])]
    #[TestWith([['items' => [], 'page' => [0, 'no', null]], true])]
    #[TestWith([['items' => [], 'page' => [0, false, ['sort' => 1]]], true])]
    #[TestWith([['items' => [], 'page' => [0, false, [[]]]], true])]
    public function test_malformed_or_mismatched_payloads_are_misses(array $payload, bool $page): void
    {
        $cache = new Repository(new ArrayStore(true, false));
        $cache->put('entry', $payload, 60);
        $manager = new QueryCacheManager('entry', cache: $cache);
        $this->assertNull($manager->retry($page ? null : fn ($items) => $items, 1, 0));
    }

    public function test_old_objects_and_disallowed_nested_values_never_reach_callers(): void
    {
        $cache = new Repository(new ArrayStore(true, false));
        $cache->put('entry', collect([['old']]), 60);
        $cache->put('full', ['items' => [['nested' => new stdClass()]]], 60);
        $manager = new QueryCacheManager('entry', 'full', cache: $cache);
        $this->assertNull($manager->retry(fn ($items) => $items, 1, 0));
        $cache->put('entry', [collect(), 0, null, null], 60);
        $this->assertNull($manager->retry(null, 1, 0));
    }

    public function test_custom_objects_collections_and_references_are_returned_intact_without_caching(): void
    {
        $client = $this->source();
        ClientCache::register($client, new Repository(new ArrayStore()));
        $query = new class($client, 'test', ['skip_bootstrap' => true, 'cache_enabled' => true]) extends QueryBuilder {
            public Collection $rows;

            protected function resultCacheScope(): string
            {
                return 'custom';
            }

            protected function processResults(array $response): Collection
            {
                return $this->rows;
            }
        };
        $value = 'mutable';
        foreach ([collect([['nested' => new stdClass()]]), new class([1]) extends Collection {},
            collect([['field' => &$value]])] as $rows) {
            $query->rows = $rows;
            for ($i = 0; $i < 2; ++$i) {
                $this->assertSame($rows, $query->get());
                $this->assertSame($rows->all(), $query->paginate(5, 1)->items());
            }
        }
        $this->assertSame(12, array_count_values(array_column($client->calls, 'method'))['search']);
    }
}
