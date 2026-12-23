<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;
use stdClass;

final class PitBoundaryTest extends TestCase
{
    public function test_ties_and_missing_business_keys_with_shared_ids_across_indices(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $indices = $this->app->make(IndexManager::class);
        $bulk = $this->app->make(BulkManager::class);
        $alias = 'lowell_esqb_test_pit_ties_' . bin2hex(random_bytes(7));
        $created = $expected = [];
        try {
            foreach ([$alias . '_a', $alias . '_b'] as $index) {
                $indices->create($index, [
                    'settings' => ['number_of_shards' => 2, 'number_of_replicas' => 0],
                    'mappings' => ['properties' => ['group' => ['type' => 'keyword']]],
                    'aliases' => [$alias => new stdClass()],
                ]);
                $created[] = $index;
                $documents = [];
                foreach (range(1, 9) as $id) {
                    $doc = ['rank' => $id];
                    if ($id % 3 !== 0) {
                        $doc['group'] = $id % 3 === 1 ? 'A' : 'B';
                    }
                    $documents[] = ['id' => $id, 'document' => $doc];
                    $expected[] = "{$index}/{$id}";
                }
                $this->assertSame(9, $bulk->createMany($index, $documents, ['refresh' => true])['succeeded']);
            }

            foreach (['asc', 'desc'] as $direction) {
                $query = (new QueryBuilder($this->app->make(EsClientInterface::class), $alias))
                    ->withIndexMetadata()->orderBy('group', 'desc');
                if ($direction === 'desc') {
                    $query->orderBy('_shard_doc', 'desc');
                }
                $actual = [];
                $previous = null;
                foreach ($query->pitIterator(4, strict: true) as $row) {
                    $actual[] = $row['_index'] . '/' . $row['_id'];
                    $sort = $row['_sort'];
                    $this->assertCount(2, $sort);
                    if ($previous !== null && $previous[0] === $sort[0]) {
                        $this->assertTrue($direction === 'asc' ? $sort[1] > $previous[1] : $sort[1] < $previous[1]);
                    }
                    $previous = $sort;
                }
                $this->assertEqualsCanonicalizing($expected, $actual);
            }

            // 非末位的 _shard_doc 不阻止 ES 追加最后一列，翻页时必须携带全部三列。
            $byShard = (new QueryBuilder($this->app->make(EsClientInterface::class), $alias))
                ->withIndexMetadata()->orderBy('_shard_doc', 'desc')->orderBy('rank');
            $actual = [];
            $previous = null;
            foreach ($byShard->pitIterator(4, strict: true) as $row) {
                $actual[] = $row['_index'] . '/' . $row['_id'];
                $sort = $row['_sort'];
                $this->assertCount(3, $sort);
                $this->assertSame($sort[0], $sort[2]);
                if ($previous !== null) {
                    $this->assertLessThan($previous[0], $sort[0]);
                }
                $previous = $sort;
            }
            $this->assertEqualsCanonicalizing($expected, $actual);
        } finally {
            foreach ($created as $index) {
                $indices->delete($index);
            }
        }
    }
}
