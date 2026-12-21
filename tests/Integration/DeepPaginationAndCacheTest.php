<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class DeepPaginationAndCacheTest extends TestCase
{
    private string $index;
    private IndexManager $indices;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Requires real Elasticsearch.');
        }
        $this->indices = $this->app->make(IndexManager::class);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->index)) {
                $this->indices->delete($this->index);
            }
        } finally {
            QueryBuilder::clearMappingCache();
            parent::tearDown();
        }
    }

    private function seedIndex(int $size, array $settings = []): void
    {
        $index = 'lowell_esqb_test_pages_' . bin2hex(random_bytes(6));
        $this->indices->create($index, [
            'settings' => $settings + ['number_of_shards' => 2, 'number_of_replicas' => 0],
            'mappings' => ['properties' => ['num' => ['type' => 'integer'], 'bucket' => ['type' => 'integer']]],
        ]);
        $this->index = $index;
        $rows = (static function () use ($size) {
            for ($n = 1; $n <= $size; $n++) {
                yield ['action' => 'index', 'id' => $n, 'document' => ['num' => $n, 'bucket' => $n % 2]];
            }
        })();
        $bulk = $this->app->make(BulkManager::class);
        $written = 0;
        foreach ($bulk->executeBatches($index, $rows, ['refresh' => false], 1000) as $batch) {
            $written += $batch['succeeded'];
        }
        $this->assertSame($size, $written);
        $this->indices->refresh($index);
    }

    private function esQuery(array $config = []): QueryBuilder
    {
        return new QueryBuilder($this->app->make(EsClientInterface::class), $this->index, $config);
    }

    public function test_search_after_and_pit_cross_the_real_ten_thousand_hit_window(): void
    {
        $this->seedIndex(10017);
        $byBucket = $this->esQuery()->orderBy('bucket')->withCache();
        try {
            (new SearchAfterIterator((clone $byBucket)->take(1000)))->rewind();
            $this->fail('A non-unique page boundary must not silently skip records.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('unique', $e->getMessage());
        }
        $ids = [];
        foreach (new SearchAfterIterator((clone $byBucket)->orderBy('num')->take(1000)) as $batch) {
            array_push($ids, ...$batch->pluck('num')->all());
        }
        $this->assertSame([...range(2, 10016, 2), ...range(1, 10017, 2)], $ids);

        // 迭代时写入并刷新，PIT 仍应完整覆盖原始快照，排序相同的行不能漏掉。
        $snapshot = [];
        foreach ($byBucket->pitIterator(777) as $row) {
            if (!$snapshot) {
                $this->app->make(DocumentManager::class)->index($this->index, 10018,
                    ['num' => 10018, 'bucket' => 1], ['refresh' => true]);
            }
            $snapshot[] = $row['num'];
        }
        sort($snapshot);
        $this->assertSame(range(1, 10017), $snapshot);
        $this->assertSame(10018, $byBucket->count());
    }

    public function test_links_cursor_and_skip_across_result_cache_hits(): void
    {
        $this->seedIndex(16);
        $query = $this->esQuery()->withCache()->orderBy('num');
        (clone $query)->take(16)->cacheFullResult()->get();
        $this->assertSame(range(4, 13), (clone $query)->skip(3)->get()->pluck('num')->all());
        $this->assertSame(range(4, 13), (clone $query)->withCache(false)->skip(3)->get()->pluck('num')->all());
        $page = $query->paginate(2, 2);
        $this->assertStringNotContainsString('last_sort', $page->previousPageUrl());
        $this->assertStringNotContainsString('last_sort', $page->nextPageUrl());
        parse_str(parse_url($page->previousPageUrl(), PHP_URL_QUERY), $args);
        request()->merge($args);
        $this->assertSame([1, 2], array_column($query->paginate(2)->items(), 'num'));

        $cursor = $this->esQuery(['max_result_window' => 4])->withCache()->orderBy('num');
        $ids = [];
        do {
            $page = $cursor->cursorPaginate(4);
            $this->assertNull($page->previousPageUrl());
            array_push($ids, ...array_column($page->items(), 'num'));
            $url = $page->nextPageUrl();
            if ($url !== null) {
                parse_str(parse_url($url, PHP_URL_QUERY), $args);
                request()->merge($args);
            }
        } while ($url !== null && count($ids) <= 16);
        $this->assertSame(range(1, 16), $ids);
    }

    public function test_simple_and_counted_pages_stop_at_the_real_index_window(): void
    {
        $this->seedIndex(18, ['max_result_window' => 5]);
        $query = $this->esQuery(['max_result_window' => 5, 'throw_exceptions' => false])
            ->where('bucket', 'term', 1)->orderBy('num')->select('bucket')->withCache();
        $operations = [];
        Telemetry::register($this->app->make(EsClientInterface::class), [
            'observer' => static function (array $event) use (&$operations) {
                if ($event['type'] === 'request') {
                    $operations[] = $event['operation'];
                }
            },
        ]);
        foreach ([1 => [1, 3], 2 => [5, 7], 3 => [9], 4 => []] as $number => $expected) {
            $page = $query->simplePaginate(2, $number, ['num as value']);
            $this->assertSame($expected, array_column($page->items(), 'value'));
            $this->assertSame($number, $page->currentPage());
            $this->assertSame($number < 3, $page->hasMorePages());
        }
        $this->assertSame(['search', 'search', 'search'], $operations);
        $this->assertSame([1], $query->take(1)->get()->pluck('bucket')->all());
        foreach ([3 => [9], 4 => []] as $number => $expected) {
            $page = $query->paginate(2, $number, ['num']);
            $this->assertSame($expected, array_column($page->items(), 'num'));
            $this->assertSame($number, $page->currentPage());
            $this->assertSame(9, $page->total());
            $this->assertSame(3, $page->lastPage());
            $this->assertNull($page->nextPageUrl());
        }
        $strict = $this->esQuery(['max_result_window' => 5])->orderBy('num');
        $this->assertNull($strict->paginate(2, 2)->nextPageUrl());
        $this->assertNull($strict->simplePaginate(2, 2)->nextPageUrl());
    }

    public function test_interleaved_scroll_tokens_stay_bound_to_the_original_snapshot(): void
    {
        $this->seedIndex(8);
        $search = fn ($bucket) => $this->esQuery()->orderBy('num')->where('bucket', 'term', $bucket);
        $even = $search(0)->scrollPaginate(2);
        $odd = $search(1)->scrollPaginate(2);
        $this->assertSame([2, 4], array_column($even->items(), 'num'));
        $this->assertSame([1, 3], array_column($odd->items(), 'num'));
        $this->assertNotSame($even->scroll_token, $odd->scroll_token);
        $this->app->make(DocumentManager::class)->delete($this->index, 8, ['refresh' => true]);
        foreach ([[$even, 0, [6, 8]], [$odd, 1, [5, 7]]] as [$page, $bucket, $expected]) {
            parse_str(parse_url($page->nextPageUrl(), PHP_URL_QUERY), $args);
            request()->merge($args);
            $last = $search($bucket)->scrollPaginate(2);
            $this->assertSame($expected, array_column($last->items(), 'num'));
            $this->assertSame(4, $last->total());
            $this->assertNull($last->nextPageUrl());
            $this->assertFalse($search($bucket)->clearScroll($page->scroll_token));
        }
    }

    public function test_visibility_and_explicit_refresh_invalidate_both_pages_and_full_results(): void
    {
        $this->seedIndex(1, ['refresh_interval' => '-1']);
        config(['elasticsearch.write.refresh' => true, 'elasticsearch.write.by_query_refresh' => true]);
        $documents = $this->app->make(DocumentManager::class);
        $query = $this->esQuery()->withCache()->cacheFullResult()->take(5)->orderBy('num');
        $verify = function (array $expected) use ($query) {
            $this->assertSame($expected, $query->get()->pluck('num')->all());
            $page = $query->paginate(5, 1);
            $this->assertSame($expected, array_column($page->items(), 'num'));
            $this->assertSame(count($expected), $page->total());
        };
        $verify([1]);
        $documents->update($this->index, 1, ['num' => 11], ['refresh' => false]);
        $verify([1]); // 主动复现未刷新时读到旧值并再次缓存。
        $this->indices->refresh($this->index);
        $verify([11]);
        $documents->update($this->index, 1, ['num' => 12]);
        $verify([12]);
        $this->app->make(BulkManager::class)->indexMany($this->index, [
            ['id' => 2, 'document' => ['num' => 20, 'bucket' => 0]],
        ]);
        $verify([12, 20]);
        $documents->deleteByQuery($this->index, ['term' => ['num' => 12]]);
        $verify([20]);
    }

    public function test_wait_for_is_visible_to_search_after_a_cached_miss(): void
    {
        $this->seedIndex(1, ['refresh_interval' => '200ms']);
        config(['elasticsearch.write.refresh' => 'wait_for']);
        $query = $this->esQuery()->withCache()->where('num', 'term', 2);
        $this->assertCount(0, $query->get());
        $this->app->make(DocumentManager::class)->create($this->index, 2, ['num' => 2]);
        $this->assertSame([2], $query->get()->pluck('num')->all());
    }
}
