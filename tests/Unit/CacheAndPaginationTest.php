<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;

class CacheAndPaginationTest extends TestCase
{
    public function test_count_with_collapse_uses_search_not_count_api(): void
    {
        $client = new FakeEsClient([], [
            'hits' => ['total' => ['value' => 0], 'hits' => []],
            'aggregations' => ['total' => ['value' => 3]],
        ], 0);
        $builder = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => false,
            'log_queries' => false,
        ]);
        $total = $builder->distinct('uniqid')->count();
        $this->assertSame(3, $total);
        $methods = array_column($client->calls, 'method');
        $this->assertContains('search', $methods);
        $this->assertNotContains('count', $methods);
    }

    public function test_search_after_without_limit_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $builder = new EsQueryBuilderIntegrated(new FakeEsClient(), 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => false,
            'log_queries' => false,
        ]);
        $builder->searchAfter([1])->get();
    }

    public function test_full_result_cache_is_readable(): void
    {
        Cache::flush();
        $client = new FakeEsClient([], [
            'hits' => [
                'total' => ['value' => 1],
                'hits' => [
                    ['_id' => '1', '_source' => ['status' => 1], 'sort' => [1]],
                ],
            ],
        ]);
        $builder = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => true,
            'cache_prefix' => 'es_test_',
            'log_queries' => false,
        ]);
        $builder->cacheFullResult(true)->take(10);
        $first = $builder->get();
        $this->assertCount(1, $first);

        $client2 = new FakeEsClient();
        $builder2 = new EsQueryBuilderIntegrated($client2, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => true,
            'cache_prefix' => 'es_test_',
            'log_queries' => false,
        ]);
        $builder2->cacheFullResult(true)->take(10);
        $second = $builder2->get();
        $this->assertCount(1, $second);
        $searchCalls = array_filter($client2->calls, fn ($c) => $c['method'] === 'search');
        $this->assertCount(0, $searchCalls);
    }

    public function test_cache_retry_falls_back_to_es(): void
    {
        Cache::flush();
        $client = new FakeEsClient([], [
            'hits' => [
                'total' => ['value' => 1],
                'hits' => [
                    ['_id' => '9', '_source' => ['status' => 9], 'sort' => [9]],
                ],
            ],
        ]);
        $builder = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => true,
            'cache_prefix' => 'es_retry_',
            'cache_retry_max' => 1,
            'cache_retry_delay' => 1000,
            'log_queries' => false,
        ]);

        // Occupy lock so get() goes to retry path
        $tmp = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => true,
            'cache_prefix' => 'es_retry_',
            'log_queries' => false,
        ]);
        $key = (function () {
            return $this->generateCacheKey();
        })->call($tmp);
        Cache::put('lock:' . $key, 1, 60);

        $result = $builder->take(5)->get();
        $this->assertCount(1, $result);
    }
}
