<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;

class SearchAfterIteratorTest extends TestCase
{
    public function test_defaults_page_size_when_limit_missing(): void
    {
        $client = new FakeEsClient([], [
            'hits' => [
                'total' => ['value' => 101],
                'hits' => array_map(fn ($id) => ['_id' => (string) $id, 'sort' => [$id]], range(1, 101)),
            ],
        ]);
        $builder = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => false,
            'log_queries' => false,
        ]);
        $builder->orderBy('id', 'asc');
        $iterator = new SearchAfterIterator($builder);
        $iterator->rewind();

        $searchCalls = array_values(array_filter($client->calls, fn ($c) => $c['method'] === 'search'));
        $this->assertNotEmpty($searchCalls);
        $this->assertSame(101, $searchCalls[0]['params']['size'] ?? null);
        $this->assertCount(100, $iterator->current());
        $this->assertSame('100', $iterator->current()->last()['_id']);
    }
}
