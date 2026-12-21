<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class MultiIndexMappingTest extends TestCase
{
    public function test_mixed_alias_never_silently_selects_a_single_sku_mapping(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $aliases = $this->app->make(AliasManager::class);
        $documents = $this->app->make(DocumentManager::class);
        $alias = 'lowell_esqb_test_mapping_' . bin2hex(random_bytes(6));
        $keyword = ['type' => 'keyword'];
        $created = [];
        try {
            foreach (['a' => ['type' => 'text', 'fields' => ['keyword' => $keyword]], 'b' => $keyword] as $id => $sku) {
                $name = $alias . '_' . $id;
                $indices->create($name, [
                    'settings' => ['number_of_replicas' => 0],
                    'mappings' => ['properties' => ['sku' => $sku, 'group' => $keyword]],
                ]);
                $created[] = $name;
                $documents->index($name, $id, ['sku' => 'ABC-102', 'group' => 'sale'], ['refresh' => true]);
                $aliases->add($alias, $name);
                $this->assertSame([$id], (new QueryBuilder($client, $name))->where('sku', 'like', 'ABC%')->get()->pluck('_id')->all());
            }

            $query = (new QueryBuilder($client, $alias))->where('group', 'sale');
            foreach (['like', '='] as $operator) {
                try {
                    $query->where('sku', $operator, 'ABC%');
                    $this->fail('Mapping inference must not depend on the first index in the response.');
                } catch (InvalidArgumentException $error) {
                    $this->assertStringContainsString('sku', $error->getMessage());
                }
            }
            $this->assertSame(2, $query->count());
            $this->assertSame(['a', 'b'], $query->whereMatch('sku', 'ABC-102')->get()->pluck('_id')->sort()->values()->all());

            $aliases->switchTo($alias, $created[0]);
            foreach ([$query->newQuery(), new QueryBuilder($client, $alias)] as $fresh) {
                $this->assertSame(['a'], $fresh->where('sku', 'like', 'ABC%')->get()->pluck('_id')->all());
            }
        } finally {
            foreach ($created as $name) {
                $indices->delete($name);
            }
            QueryBuilder::clearMappingCache($alias);
        }
    }
}
