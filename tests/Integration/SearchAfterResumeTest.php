<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Illuminate\Support\Collection;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class SearchAfterResumeTest extends TestCase
{
    public function test_each_traversal_resumes_at_the_original_boundary(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_resume_' . bin2hex(random_bytes(6));
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'n' => ['type' => 'integer'], 'bucket' => ['type' => 'integer'], 'rank' => ['type' => 'unsigned_long'],
            ]],
        ]);
        try {
            $rows = [];
            foreach (range(1, 6) as $n) {
                $rows[] = ['id' => $n, 'document' => [
                    'n' => $n, 'bucket' => intdiv($n - 1, 3), 'rank' => '1844674407370955161' . ($n - 1),
                ]];
            }
            $result = $this->app->make(BulkManager::class)->indexMany($index, $rows, ['refresh' => true]);
            $this->assertSame(6, $result['succeeded']);

            $query = (new QueryBuilder($client, $index))->orderBy('n')->searchAfter([3])->take(2)->withCache();
            $this->assertSame([4, 5], $query->get()->pluck('n')->all());
            $this->assertPages($query, [[4, 5], [6]]);
            $this->assertSame([4, 5], $query->get()->pluck('n')->all());
            $this->assertPages((clone $query)->searchAfter([6]), []);
            $this->assertPages((clone $query)->clearSearchAfter()->skip(3), [[4, 5], [6]]);

            $multi = new class($client, $index, ['max_result_window' => 2]) extends QueryBuilder {
                public array $hidden = [];

                protected function processResults(array $response): Collection
                {
                    return parent::processResults($response)->reject(fn ($row) => in_array($row['n'], $this->hidden, true));
                }
            };
            // 复合排序为 3, 2, 1, 6, 5, 4。边界中的 unsigned_long 必须保持十进制字符串。
            $multi->orderBy('bucket')->orderBy('rank', 'desc')->take(2);
            $first = $multi->cursorPaginate(2, 1);
            $this->assertSame([3, 2], array_column($first->items(), 'n'));
            $this->assertSame([0, '18446744073709551611'], $first->last_sort);
            $multi->searchAfter($first->last_sort);
            $this->assertPages($multi, [[1, 6], [5, 4]]);
            $multi->hidden = [1, 6];
            $this->assertPages($multi, [[5, 4]]);
            $multi->hidden = [1, 6, 5, 4];
            $this->assertPages($multi, []);
        } finally {
            $indices->delete($index);
        }
    }

    private function assertPages(QueryBuilder $query, array $expected): void
    {
        $iterator = new SearchAfterIterator($query);
        for ($round = 0; $round < 2; ++$round) {
            $pages = [];
            foreach ($iterator as $key => $page) {
                $this->assertSame(count($pages), $key);
                $pages[] = $page->pluck('n')->all();
                $this->assertLessThanOrEqual(count($expected), count($pages));
            }
            $this->assertSame($expected, $pages);
        }
    }
}
