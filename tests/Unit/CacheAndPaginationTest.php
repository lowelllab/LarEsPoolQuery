<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class CacheAndPaginationTest extends TestCase
{
    public function test_count_with_collapse_uses_search_not_count_api(): void
    {
        $client = new FakeEsClient([], [
            'hits' => ['total' => ['value' => 0], 'hits' => []],
            'aggregations' => ['total' => ['value' => 3], 'missing_group' => ['doc_count' => 0]],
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

    private function cachedBuilder(FakeEsClient $client): EsQueryBuilderIntegrated
    {
        return new class($client, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => true,
            'cache_prefix' => 'es_test_',
            'cache_retry_max' => 1,
            'cache_retry_delay' => 1000,
        ]) extends EsQueryBuilderIntegrated {
            public int $retries = 0;

            public function lockCurrentPage(): void
            {
                Cache::lock('lock:' . $this->generateCacheKey(), 60)->get();
            }

            protected function retryGetCache(string $cacheKey, ?string $fullKey = null): Collection
            {
                ++$this->retries;
                return parent::retryGetCache($cacheKey, $fullKey);
            }
        };
    }

    private function singleHit(string $relation = 'eq'): FakeEsClient
    {
        return new FakeEsClient([], ['hits' => [
            'total' => ['value' => 1, 'relation' => $relation],
            'hits' => [['_id' => '9', '_source' => ['status' => 9], 'sort' => [9]]],
        ]], 1);
    }

    public function test_full_result_cache_is_readable(): void
    {
        $client = $this->singleHit();
        $this->cachedBuilder($client)->cacheFullResult()->take(10)->get();
        $client->calls = [];

        $slice = $this->cachedBuilder($client)->take(1)->get();
        $this->assertSame(['9'], $slice->pluck('_id')->all());
        $this->assertSame([], $client->calls);
    }

    public function test_cache_retry_falls_back_to_es(): void
    {
        $client = $this->singleHit();
        $builder = $this->cachedBuilder($client)->take(5);
        $builder->lockCurrentPage();

        $this->assertSame(['9'], $builder->get()->pluck('_id')->all());
        $this->assertSame(1, $builder->retries);
        $this->assertSame(['search'], array_column($client->calls, 'method'));
    }

    public function test_clear_index_cache_refreshes_get_and_paginate_on_the_same_builder(): void
    {
        $client = new class([], [], 1) extends FakeEsClient {
            public string $id = 'before';

            public function search(array $params): array
            {
                return ['hits' => ['total' => 1, 'hits' => [['_id' => $this->id]]]];
            }
        };
        $builder = $this->cachedBuilder($client)->take(5);
        $read = fn () => [$builder->get()->first()['_id'], $builder->paginate(5, 1)->items()[0]['_id']];
        $this->assertSame(['before', 'before'], $read());
        $client->id = 'after';
        $this->assertSame(['before', 'before'], $read());

        EsQueryBuilderIntegrated::clearIndexCache('test_index');
        $this->assertSame(['after', 'after'], $read());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_search_after_never_replays_the_first_page_from_full_cache(bool $locked): void
    {
        $client = new class extends FakeEsClient {
            public function search(array $params): array
            {
                $empty = parent::search($params);
                return isset($params['body']['search_after']) ? $empty : ['hits' => [
                    'total' => ['value' => 1], 'hits' => [['_id' => '9', 'sort' => [9]]],
                ]];
            }
        };
        $first = $this->cachedBuilder($client)->orderBy('status')->take(1)->cacheFullResult()->get();
        $client->calls = [];
        $cursor = $this->cachedBuilder($client)->orderBy('status')->take(1)
            ->cacheFullResult()->searchAfter($first->last()['_sort']);
        if ($locked) {
            $cursor->lockCurrentPage();
        }

        $this->assertCount(0, $cursor->get());
        $this->assertSame((int) $locked, $cursor->retries);
        $this->assertSame([9], $client->calls[0]['params']['body']['search_after']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_select_aliases_are_isolated_in_get_and_paginate_caches(bool $full): void
    {
        $query = $this->cachedBuilder($this->singleHit())->cacheFullResult($full)->take(1);
        foreach (['state', 'level'] as $alias) {
            $query->select("status as {$alias}");
            $this->assertSame(9, $query->get()->first()[$alias]);
            $this->assertSame(9, $query->paginate(1, 1)->items()[0][$alias]);
        }
    }

    public function test_lower_bound_total_cannot_prove_a_result_is_complete(): void
    {
        $client = $this->singleHit('gte');
        $query = $this->cachedBuilder($client)->cacheFullResult()->take(1);
        $query->get();
        $query->skip(1)->get();
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));
    }

    public function test_cached_pages_rebuild_links_for_the_current_request(): void
    {
        $client = $this->singleHit();
        $query = $this->cachedBuilder($client)->orderBy('status');
        request()->query->set('view', 'first');
        $query->paginate(1, 1);
        request()->query->set('view', 'second');
        $page = $query->paginate(1, 1);

        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertStringContainsString('view=second', $page->url(2));
        $this->assertSame([9], $page->last_sort);
    }

    public function test_business_sort_is_not_a_cursor_on_unsorted_results(): void
    {
        $client = new FakeEsClient([], [
            'hits' => ['total' => 1, 'hits' => [['_id' => '1', '_source' => ['sort' => 3]]]],
        ], 1);
        $builder = $this->cachedBuilder($client);
        $page = $builder->paginate(1);
        $this->assertSame(3, $page->items()[0]['sort']);
        $this->assertStringNotContainsString('last_sort', $page->url(2));
        $this->assertNull($builder->getLastSortValue(collect([['_sort' => null, 'sort' => [3]]])));
        $this->assertSame([3], $builder->getLastSortValue(collect([['sort' => [3]]])));
    }

    public function test_search_after_uses_the_cursor_even_beyond_the_offset_window(): void
    {
        $client = $this->singleHit();
        $page = $this->cachedBuilder($client)->orderBy('status')->searchAfter([8])->paginate(1, 10001);
        $this->assertSame(10001, $page->currentPage());
        $this->assertArrayNotHasKey('from', $client->calls[0]['params']);
        $this->assertSame([8], $client->calls[0]['params']['body']['search_after']);
    }

    public function test_search_after_requires_an_explicit_sort(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sort');
        $this->cachedBuilder($this->singleHit())->take(1)->searchAfter([8])->get();
    }

    public function test_automatic_pagination_keeps_an_explicit_cursor_for_large_results(): void
    {
        $client = new FakeEsClient([], [], 200001);
        $this->cachedBuilder($client)->orderBy('id')->searchAfter([20])->autoPaginate(10);
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertSame([20], $client->calls[0]['params']['body']['search_after']);
        $this->assertArrayNotHasKey('scroll', $client->calls[0]['params']);
    }

    public function test_custom_scroll_store_keeps_the_latest_id_and_leaves_session_untouched(): void
    {
        $client = new class([], [
            '_scroll_id' => 'first',
            'hits' => ['total' => ['value' => 3], 'hits' => [['_id' => '1'], ['_id' => '2']]],
        ]) extends FakeEsClient {
            public function scroll(array $params): array
            {
                parent::scroll($params);
                return ['_scroll_id' => 'second', 'hits' => ['total' => ['value' => 3], 'hits' => [['_id' => '3']]]];
            }
        };
        $id = null;
        $store = function ($next = null) use (&$id) {
            return $id = $next ?? $id;
        };
        $query = $this->cachedBuilder($client)->orderBy('id');
        $query->scrollPaginate(2, '30s', $store);
        $this->assertSame('first', $id);
        request()->merge(['page' => 2]);
        $page = $query->scrollPaginate(2, '30s', $store);
        $this->assertSame('3', $page->items()[0]['_id']);
        $this->assertSame(['search', 'scroll', 'clearScroll'], array_column($client->calls, 'method'));
        $this->assertSame(['scroll_id' => 'first', 'scroll' => '30s'], $client->calls[1]['params']);
        $this->assertSame('second', $client->calls[2]['params']['scroll_id']);
        $this->assertSame('second', $id);
        $this->assertFalse(session()->has('es_scroll_id'));
        $this->assertFalse(session()->has('es_scroll_contexts'));
    }
}
