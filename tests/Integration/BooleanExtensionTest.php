<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class BooleanExtensionTest extends TestCase
{
    public function test_wrapping_the_original_should_group_preserves_percentage_semantics_and_score(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_bool_scope_' . bin2hex(random_bytes(6));
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => ['category' => ['type' => 'keyword'], 'cost' => ['type' => 'integer']]],
        ]);
        try {
            $bulk = $this->app->make(BulkManager::class)->createMany($index, [
                ['id' => 1, 'document' => ['category' => 'book', 'cost' => 1]],
                ['id' => 2, 'document' => ['category' => 'pen', 'cost' => 2]],
                ['id' => 3, 'document' => ['category' => 'book', 'cost' => 0]],
            ], ['refresh' => true]);
            $this->assertSame(3, $bulk['succeeded']);

            $query = new class($client, $index) extends QueryBuilder {
                public string $scope = 'none';

                protected function buildParams(bool $count = false): array
                {
                    $params = parent::buildParams($count);
                    $filter = ['range' => ['cost' => ['gte' => 1]]];
                    if ($this->scope === 'wrapped') {
                        $params['body']['query'] = ['bool' => [
                            'must' => [$params['body']['query']], 'filter' => [$filter],
                        ]];
                    } elseif ($this->scope === 'same') {
                        $params['body']['query']['bool']['filter'][] = $filter;
                    }
                    return $params;
                }
            };
            $query->orWhere('category', 'term', 'book')->orderBy('cost')->withCache();

            // 一条 should 的 75% 向下取整为 0。同层 filter 使该 should 仅参与计分。
            $scores = [];
            foreach ([
                ['none', '75%', ['3', '1']],
                ['same', '75%', ['1', '2']],
                ['wrapped', '75%', ['1']],
                ['same', 1, ['1']],
            ] as [$scope, $minimum, $expected]) {
                $query->scope = $scope;
                $query->minimumShouldMatch($minimum);
                $body = json_decode($query->toDslJson(), true, 512, JSON_THROW_ON_ERROR);
                $bool = $body['query']['bool'];
                $group = $scope === 'wrapped' ? $bool['must'][0]['bool'] : $bool;
                $this->assertSame($minimum, $group['minimum_should_match']);
                $this->assertSame($expected, $query->get()->pluck('_id')->all());
                $this->assertSame(count($expected), $query->count());
                $page = $query->paginate(3, 1);
                $this->assertSame($expected, array_column($page->items(), '_id'));
                $this->assertSame(count($expected), $page->total());

                $body['track_scores'] = true;
                $hits = $client->search(['index' => $index, 'body' => $body])['hits']['hits'];
                $this->assertSame($expected, array_column($hits, '_id'));
                $scores[$scope][$minimum] = array_column($hits, '_score', '_id');
            }
            $this->assertGreaterThan(0, $scores['none']['75%'][1]);
            $this->assertSame($scores['none']['75%'][1], $scores['wrapped']['75%'][1]);
            $this->assertContains($scores['same']['75%'][2], [0, 0.0]);
            $this->assertSame($scores['wrapped']['75%'], $scores['same'][1]);
        } finally {
            $indices->delete($index);
        }
    }
}
