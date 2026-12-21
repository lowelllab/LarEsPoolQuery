<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class ConditionSemanticsTest extends TestCase
{
    private string $index;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $name = 'lowell_esqb_test_conditions_' . bin2hex(random_bytes(6));
        $this->app->make(IndexManager::class)->create($name, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'text'],
                'title' => ['type' => 'text', 'analyzer' => 'standard', 'search_analyzer' => 'keyword'],
                'related' => ['type' => 'integer'],
            ]],
        ]);
        $this->index = $name;
        $result = $this->app->make(BulkManager::class)->indexMany($name, [
            ['id' => 1, 'document' => ['id' => 1, 'name' => 'Blue Chair', 'title' => 'blue chair', 'related' => [1, 3]]],
            ['id' => 2, 'document' => ['id' => 2, 'name' => 'Green Desk']],
            ['id' => 3, 'document' => ['id' => 3, 'name' => 'Blue Sofa']],
        ], ['refresh' => true]);
        $this->assertSame(3, $result['succeeded']);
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

    private function esQuery(): QueryBuilder
    {
        return new QueryBuilder($this->app->make(EsClientInterface::class), $this->index);
    }

    private function ids(QueryBuilder $query): array
    {
        return $query->orderBy('id')->get()->pluck('id')->all();
    }

    public function test_analyzed_text_comparisons_and_explicit_search_analyzer(): void
    {
        $this->assertSame([1, 3], $this->ids($this->esQuery()->where('name', 'Blue Chair')));
        foreach (['!=', '<>'] as $operator) {
            $this->assertSame([2], $this->ids($this->esQuery()->where('name', $operator, 'Blue Chair')));
        }
        $this->assertSame([], $this->ids($this->esQuery()->where('title', 'blue chair')));
        $this->assertSame([], $this->ids($this->esQuery()->whereMatch('title', 'blue chair')));
        $this->assertSame([], $this->ids($this->esQuery()->where('title', 'match', 'blue chair')));
        $this->assertSame([1], $this->ids($this->esQuery()->where('title', 'match', [
            'query' => 'blue chair', 'analyzer' => 'standard',
        ])));
    }

    public function test_sparse_and_repeated_keys_and_native_terms_lookup(): void
    {
        $this->assertSame([1, 2], $this->ids($this->esQuery()->whereIn('id', array_filter([0, 1, 2]))));
        $this->assertSame([3], $this->ids($this->esQuery()->whereNotIn('id', [2 => 1, 8 => 2])));
        $values = (static function () {
            yield 0 => 1;
            yield 0 => 2;
        })();
        $query = $this->esQuery()->whereArray(['id' => $values], 'filter', 'not in');
        $this->assertSame(2, $query->queryStats()['terms_values']);
        $this->assertSame([3], $this->ids($query));
        $this->assertSame([1, 3], $this->ids($this->esQuery()->whereIn('id', [
            'index' => $this->index, 'id' => '1', 'path' => 'related',
        ])));
    }
}
