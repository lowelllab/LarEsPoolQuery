<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Advanced\QueryLanguages;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class ExportGuardrailsTest extends TestCase
{
    public function test_strict_shard_doc_and_sql_exports_read_every_row_across_pages(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_guardrails_' . bin2hex(random_bytes(7));
        $indices->create($index, [
            'settings' => ['number_of_shards' => 2, 'number_of_replicas' => 0],
            'mappings' => ['properties' => ['num' => ['type' => 'integer']]],
        ]);
        try {
            $numbers = range(1, 17);
            $docs = array_map(static fn ($num) => ['id' => "doc-$num", 'document' => ['num' => $num]], $numbers);
            $result = $this->app->make(BulkManager::class)->createMany($index, $docs, ['refresh' => true]);
            $this->assertSame(count($numbers), $result['succeeded']);

            $pit = $this->app->make(PointInTime::class);
            foreach (['asc' => [], 'desc' => ['sort' => ['_shard_doc' => 'desc']]] as $order => $body) {
                $previous = null;
                $ids = [];
                foreach ($pit->iterate($index, $body, 3, strict: true) as $hit) {
                    $ids[] = $hit['_id'];
                    $this->assertCount(1, $hit['sort']);
                    $value = $hit['sort'][0];
                    if ($previous !== null) {
                        $this->assertTrue($order === 'asc' ? $value > $previous : $value < $previous);
                    }
                    $previous = $value;
                }
                $this->assertEqualsCanonicalizing(array_column($docs, 'id'), $ids);
            }

            $sql = $this->app->make(QueryLanguages::class);
            $query = 'SELECT num FROM "' . $index . '" ORDER BY num';
            $rows = iterator_to_array($sql->sqlRows($query, fetchSize: 3));
            $this->assertSame(array_map(static fn ($num) => [$num], $numbers), $rows);
        } finally {
            $indices->delete($index);
        }
    }
}
