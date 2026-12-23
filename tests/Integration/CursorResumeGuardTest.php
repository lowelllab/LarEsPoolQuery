<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class CursorResumeGuardTest extends TestCase
{
    public function test_resume_uses_the_saved_tuple_even_after_reference_mutation_and_corrupt_cache(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $name = 'lowell_esqb_test_cursor_resume_' . bin2hex(random_bytes(6));
        $index = new IntegrationIndex($client, $name);
        $cache = new Repository(new ArrayStore());
        ClientCache::register($client, $cache);
        try {
            $index->recreate();
            $index->bulkIndex(array_map(static fn ($id) => ['id' => $id], range(1, 6)));
            $query = new class($client, $name, ['max_result_window' => 2]) extends QueryBuilder {
                protected function getPaginateCacheKey(int $page, int $perPage): string
                {
                    return 'resume-page-' . $page;
                }
            };
            $position = 2;
            $query->orderBy('id')->searchAfter([&$position])->take(2)->withCache();
            $iterator = new SearchAfterIterator($query);
            $position = 5;
            $page = $query->cursorPaginate(2, 2);
            $this->assertSame(['3', '4'], array_column($page->items(), '_id'));
            $this->assertSame([4], $page->last_sort);

            // 未损坏的命中和总数不能掩盖错误的续读位置，否则下一次请求会跳过 ID 5。
            $payload = $cache->get('resume-page-2');
            $this->assertSame([4], $payload['page'][2]);
            $payload['page'][2] = [5];
            $cache->put('resume-page-2', $payload, 60);
            $again = $query->cursorPaginate(2, 2);
            $this->assertSame([4], $again->last_sort);
            $this->assertSame($page->nextPageUrl(), $again->nextPageUrl());
            $last = (clone $query)->searchAfter($again->last_sort)->cursorPaginate(2, 3);
            $this->assertSame(['5', '6'], array_column($last->items(), '_id'));
            $this->assertNull($last->nextPageUrl());
            foreach ([0, 6] as $position) {
                $ids = [];
                foreach ($iterator as $batch) {
                    array_push($ids, ...$batch->pluck('_id')->all());
                }
                $this->assertSame(['3', '4', '5', '6'], $ids);
            }
        } finally {
            $index->delete();
            QueryBuilder::clearMappingCache($name);
        }
    }
}
