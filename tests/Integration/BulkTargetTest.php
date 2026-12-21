<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Generator;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Throwable;
use UnexpectedValueException;

final class BulkTargetTest extends TestCase
{
    private const PHYSICAL = ['require_physical_index' => true];
    private IndexManager $indices;
    private AliasManager $aliases;
    private BulkManager $bulk;
    private DocumentManager $documents;
    private string $index;
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $this->indices = $this->app->make(IndexManager::class);
        $this->aliases = $this->app->make(AliasManager::class);
        $this->bulk = $this->app->make(BulkManager::class);
        $this->documents = $this->app->make(DocumentManager::class);
        $this->index = 'lowell_esqb_test_bulk_' . bin2hex(random_bytes(7));
        $this->createIndex($this->index);
    }

    private function createIndex(string $name): void
    {
        $this->created[$name] = true;
        $this->indices->create($name, ['settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0]]);
    }

    protected function tearDown(): void
    {
        try {
            // 后建的索引可能绑定了原索引名作为别名，先删除它以释放该名称。
            foreach (array_reverse(array_keys($this->created)) as $index) {
                if ($this->indices->exists($index)) {
                    $this->indices->delete($index);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    /** 第一批恰好装满，第二批走生成器末尾的余量提交分支。 */
    private function afterFirstBatch(): Generator
    {
        $batches = $this->bulk->executeBatches($this->index, [
            ['action' => 'index', 'id' => 1, 'document' => ['sku' => 'one']],
            ['action' => 'index', 'id' => 2, 'document' => ['sku' => 'two']],
            ['action' => 'index', 'id' => 3, 'document' => ['sku' => 'three']],
        ], self::PHYSICAL, 2);
        $first = $batches->current();
        $this->assertSame(2, $first['succeeded']);
        $this->assertSame($this->index, $first['items'][0]['index']['_index']);
        $this->assertTrue($this->documents->exists($this->index, 2));
        $this->assertFalse($this->documents->exists($this->index, 3));
        return $batches;
    }

    public function test_physical_target_stays_on_the_same_index_across_a_write_alias_switch(): void
    {
        $alias = $this->index . '_write';
        $other = $this->index . '_next';
        $this->createIndex($other);
        $this->aliases->add($alias, $this->index, ['is_write_index' => true]);
        $batches = $this->afterFirstBatch();
        $this->aliases->switchTo($alias, $other);
        $this->assertSame([$other], $this->aliases->indexesFor($alias));

        $batches->next();
        $this->assertSame(1, $batches->current()['succeeded']);
        $this->assertSame($this->index, $batches->current()['items'][0]['index']['_index']);
        foreach ([1, 2, 3] as $id) {
            $this->assertTrue($this->documents->exists($this->index, $id));
            $this->assertFalse($this->documents->exists($other, $id));
        }
    }

    public function test_convenience_method_rejects_a_write_alias_before_the_first_write(): void
    {
        $alias = $this->index . '_write';
        $this->aliases->add($alias, $this->index, ['is_write_index' => true]);
        $rows = [['id' => 1, 'document' => ['sku' => 'one']]];
        try {
            $this->bulk->indexMany($alias, $rows, self::PHYSICAL);
            $this->fail('A write alias cannot be used as a physical target.');
        } catch (InvalidArgumentException) {
            $this->assertFalse($this->documents->exists($this->index, 1));
        }

        $result = $this->bulk->indexMany($alias, $rows, ['require_alias' => true]);
        $this->assertSame(1, $result['succeeded']);
        $this->assertTrue($this->documents->exists($this->index, 1));
    }

    public function test_next_batch_rejects_a_new_index_with_the_same_name(): void
    {
        $batches = $this->afterFirstBatch();
        $uuid = $this->indices->getSettings($this->index)[$this->index]['settings']['index']['uuid'];
        $this->indices->delete($this->index);
        $this->createIndex($this->index);
        $this->assertNotSame($uuid, $this->indices->getSettings($this->index)[$this->index]['settings']['index']['uuid']);

        try {
            $batches->next();
            $this->fail('The original index UUID must be checked again before writing.');
        } catch (UnexpectedValueException) {
            $this->assertFalse($this->documents->exists($this->index, 3));
        }
    }

    public function test_next_batch_rejects_an_alias_that_replaced_the_original_index(): void
    {
        $batches = $this->afterFirstBatch();
        $this->indices->delete($this->index);
        $other = $this->index . '_next';
        $this->createIndex($other);
        $this->aliases->add($this->index, $other, ['is_write_index' => true]);

        try {
            $batches->next();
            $this->fail('The original name now resolves to a different physical index.');
        } catch (InvalidArgumentException) {
            $this->assertFalse($this->documents->exists($other, 3));
        }
    }

    public function test_next_batch_does_not_auto_create_a_deleted_target(): void
    {
        $batches = $this->afterFirstBatch();
        $this->indices->delete($this->index);
        try {
            $batches->next();
        } catch (Throwable $error) {
            $this->assertSame(404, $error->getCode());
            $this->assertFalse($this->indices->exists($this->index));
            return;
        }
        $this->fail('The missing index must be detected before bulk can auto-create it.');
    }
}
