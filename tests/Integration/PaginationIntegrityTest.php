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

final class PaginationIntegrityTest extends TestCase
{
    private EsClientInterface $client;
    private string $index;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $this->client = $this->app->make(EsClientInterface::class);
        $index = 'lowell_esqb_test_integrity_' . bin2hex(random_bytes(6));
        $this->app->make(IndexManager::class)->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'num' => ['type' => 'integer'], 'optional' => ['type' => 'integer'],
                'rank' => ['type' => 'unsigned_long'],
            ]],
        ]);
        $this->index = $index;
        $rows = [];
        foreach (range(1, 5) as $i) {
            $document = ['num' => $i, 'rank' => '1844674407370955161' . $i];
            if ($i === 1) {
                $document['optional'] = 0;
            } elseif ($i === 2) {
                $document['optional'] = null;
            }
            $rows[] = ['id' => (string) $i, 'document' => $document];
        }
        $this->app->make(BulkManager::class)->indexMany($index, $rows, ['refresh' => true]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->index)) {
                $this->app->make(IndexManager::class)->delete($this->index);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_missing_and_explicit_null_form_one_reachable_group_separate_from_zero(): void
    {
        $query = (new QueryBuilder($this->client, $this->index))->orderBy('num')->distinct('optional')->withCache();
        $this->assertSame(['1', '2'], $query->get()->pluck('_id')->all());
        $this->assertSame(2, $query->count());
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $first = $query->paginate(1, 1);
            $this->assertSame(2, $first->total());
            $this->assertSame(['1'], array_column($first->items(), '_id'));
            $this->assertNotNull($first->nextPageUrl());
            $second = $query->paginate(1, 2);
            $this->assertSame(['2'], array_column($second->items(), '_id'));
            $this->assertNotNull($second->previousPageUrl());
            $this->assertNull($second->nextPageUrl());
        }
        $this->assertSame(1, (clone $query)->whereNull('optional')->count());
        $this->assertSame(1, (clone $query)->whereNotNull('optional')->count());
        $this->assertSame(0, (clone $query)->where('num', '>', 5)->count());
        $cursor = $query->newQuery()->orderBy('optional')->distinct('optional');
        $first = $cursor->cursorPaginate(1);
        $this->assertSame(2, $first->total());
        $this->assertSame([0], $first->last_sort);
        $this->assertTrue($first->hasMorePages());
        $missing = $cursor->searchAfter($first->last_sort)->cursorPaginate(1, 2);
        $this->assertCount(1, $missing->items());
        $this->assertNull($missing->items()[0]['optional'] ?? null);
        $this->assertFalse($missing->hasMorePages());
    }

    public function test_result_filtering_never_drops_later_batches_or_consumes_a_pit_limit(): void
    {
        $query = new class($this->client, $this->index, ['max_result_window' => 2]) extends QueryBuilder {
            public array $hidden = [];

            protected function processResults(array $response): Collection
            {
                return parent::processResults($response)->reject(fn ($row) => in_array($row['num'], $this->hidden, true));
            }

            protected function resultCacheScope(): string
            {
                return 'visible-' . implode('-', $this->hidden);
            }
        };
        $query->orderBy('num')->withCache();
        foreach ([[1], [1, 2, 3], [1, 3, 5], [3, 4, 5], [1, 2, 3, 4, 5]] as $hidden) {
            $query->hidden = $hidden;
            $expected = array_map('strval', array_values(array_diff(range(1, 5), $hidden)));
            $this->assertSame($expected, $this->cursorIds($query));
            $this->assertSame($expected, $this->iteratorIds($query));
            $this->assertSame($expected, array_column(iterator_to_array($query->pitIterator(2)), '_id'));
            $limited = (clone $query)->take(2)->pitIterator(1);
            $this->assertSame(array_slice($expected, 0, 2), array_column(iterator_to_array($limited), '_id'));
        }
    }

    public function test_adjacent_unsigned_long_values_round_trip_in_both_directions(): void
    {
        foreach (['asc', 'desc'] as $direction) {
            $query = (new QueryBuilder($this->client, $this->index))->orderBy('rank', $direction)->withCache();
            $expected = $direction === 'asc' ? ['1', '2', '3', '4', '5'] : ['5', '4', '3', '2', '1'];
            $sort = array_map(static fn ($id) => ['1844674407370955161' . $id], $expected);
            $this->assertSame($sort, $query->get()->pluck('_sort')->all());
            $this->assertSame($expected, $this->cursorIds($query));
            $this->assertSame($expected, $this->iteratorIds($query));
            $this->assertSame($expected, array_column(iterator_to_array($query->pitIterator(2)), '_id'));
            $this->assertSame(array_slice($expected, 2, 2),
                (clone $query)->searchAfter($sort[1])->take(2)->get()->pluck('_id')->all());
        }
    }

    private function cursorIds(QueryBuilder $query): array
    {
        $ids = [];
        try {
            do {
                $page = $query->cursorPaginate(2);
                $this->assertSame(5, $page->total());
                $this->assertSame($page->items(), $query->cursorPaginate(2)->items());
                array_push($ids, ...array_column($page->items(), '_id'));
                $url = $page->nextPageUrl();
                if ($url !== null) {
                    $this->assertCount(2, $page->items());
                    $this->assertLessThan(5, count($ids));
                    parse_str(parse_url($url, PHP_URL_QUERY), $params);
                    $this->assertSame($page->items()[1]['_sort'], json_decode($params['last_sort'], true));
                    request()->replace($params);
                }
            } while ($url !== null);
        } finally {
            request()->replace([]);
        }
        return $ids;
    }

    private function iteratorIds(QueryBuilder $query): array
    {
        $ids = [];
        foreach (new SearchAfterIterator((clone $query)->take(2)) as $batch) {
            array_push($ids, ...$batch->pluck('_id')->all());
            $this->assertLessThanOrEqual(5, count($ids));
        }
        return $ids;
    }
}
