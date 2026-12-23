<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class LikeWhitespaceTest extends TestCase
{
    public function test_literal_leading_and_trailing_spaces_match_native_wildcard_and_isolate_cached_pages(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_spaces_' . bin2hex(random_bytes(6));
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => ['sku' => ['type' => 'keyword'], 'rank' => ['type' => 'integer']]],
        ]);
        try {
            $result = $this->app->make(BulkManager::class)->createMany($index, [
                ['id' => 1, 'document' => ['sku' => 'AB', 'rank' => 1]],
                ['id' => 2, 'document' => ['sku' => 'AB ', 'rank' => 2]],
                ['id' => 3, 'document' => ['sku' => ' AB', 'rank' => 3]],
            ], ['refresh' => true]);
            $this->assertSame(3, $result['succeeded']);
            $all = ['1', '2', '3'];
            foreach (['% ' => ['2'], ' %' => ['3'], ' AB' => ['3'], 'A_ ' => ['2']] as $pattern => $expected) {
                $native = $client->search(['index' => $index, 'body' => [
                    'query' => ['wildcard' => ['sku' => strtr($pattern, ['%' => '*', '_' => '?'])]],
                ]]);
                $this->assertSame($expected, array_column($native['hits']['hits'], '_id'));
                // 同一客户端和索引，先预热旧模式，再按保留空白的模式查询，最后复读旧模式。
                foreach ([false, true, false] as $preserve) {
                    $base = new QueryBuilder($client, $index, ['like_preserve_whitespace' => $preserve]);
                    $positive = $preserve ? $expected : (trim($pattern) === '%' ? $all : ['1']);
                    foreach (['like' => $positive, 'not like' => array_values(array_diff($all, $positive))] as $op => $ids) {
                        $query = $base->newQuery()->withCache()->where('sku', $op, $pattern)->orderBy('rank');
                        $page = $query->paginate(5, 1);
                        $this->assertSame($ids, array_column($page->items(), '_id'));
                        $this->assertSame(count($ids), $page->total());
                        $this->assertSame(count($ids), $query->count());
                    }
                }
            }
        } finally {
            $indices->delete($index);
        }
    }
}
