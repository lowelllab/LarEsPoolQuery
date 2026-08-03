<?php

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;

class QueryBuilderIntegrationTest extends TestCase
{
    private ?IntegrationIndex $index = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing');
        }
        EsQueryBuilderIntegrated::clearMappingCache();
        $client = $this->makeClient();
        $this->index = new IntegrationIndex($client, 'lowell_esqb_test_' . uniqid());
        $this->index->recreate();
        $this->index->bulkIndex([
            ['id' => 1, 'uniqid' => 'U-001', 'name_cn' => '红色沙发', 'status' => 1, 'group' => 'A'],
            ['id' => 2, 'uniqid' => 'U-002', 'name_cn' => '蓝色椅子', 'status' => 1, 'group' => 'A'],
            ['id' => 3, 'uniqid' => 'U-003', 'name_cn' => '绿色沙发', 'status' => 0, 'group' => 'B'],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->index) {
            $this->index->delete();
        }
        EsQueryBuilderIntegrated::clearMappingCache();
        parent::tearDown();
    }

    private function makeClient()
    {
        return EsClientFactory::fromConfig([
            'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
            'username' => getenv('ES_USERNAME') ?: 'elastic',
            'password' => getenv('ES_PASSWORD'),
            'ssl_verification' => false,
        ]);
    }

    private function builder(): EsQueryBuilderIntegrated
    {
        return new EsQueryBuilderIntegrated($this->makeClient(), $this->index->name(), [
            'cache_enabled' => false,
            'log_queries' => false,
            'throw_exceptions' => true,
        ]);
    }

    public function test_term_and_match_filters(): void
    {
        $rows = $this->builder()->where('status', 1)->take(10)->get();
        $this->assertGreaterThanOrEqual(2, $rows->count());

        $sofa = $this->builder()->where('name_cn', 'match', '沙发')->take(10)->get();
        $this->assertGreaterThanOrEqual(1, $sofa->count());
    }

    public function test_paginate_and_search_after(): void
    {
        $page1 = $this->builder()->orderBy('id', 'asc')->paginate(2, 1);
        $this->assertCount(2, $page1->items());
        $lastSort = $page1->last_sort ?? null;
        $this->assertNotEmpty($lastSort);

        $page2 = $this->builder()
            ->orderBy('id', 'asc')
            ->searchAfter($lastSort)
            ->take(2)
            ->get();
        $this->assertGreaterThanOrEqual(1, $page2->count());
        $ids1 = collect($page1->items())->pluck('id')->all();
        $ids2 = $page2->pluck('id')->all();
        $this->assertEmpty(array_intersect($ids1, $ids2));
    }

    public function test_distinct_count(): void
    {
        $total = $this->builder()->distinct('group')->count();
        $this->assertSame(2, $total);
    }
}
