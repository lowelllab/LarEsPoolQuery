<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class MappingLifecycleTest extends TestCase
{
    public function test_new_queries_follow_external_alias_switch_with_mapping_cache_disabled(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $documents = $this->app->make(DocumentManager::class);
        $alias = 'lowell_esqb_test_mapping_lifecycle_' . bin2hex(random_bytes(6));
        $created = [];
        try {
            foreach (['keyword', 'text'] as $type) {
                $name = $alias . '_' . $type;
                $indices->create($name, [
                    'settings' => ['number_of_replicas' => 0],
                    'mappings' => ['properties' => ['title' => ['type' => $type], 'created' => ['type' => 'date']]],
                ]);
                $created[] = $name;
                $documents->index($name, $type, ['title' => 'Red Fox', 'created' => '2026-03-01'], ['refresh' => true]);
            }
            $this->app->make(AliasManager::class)->add($alias, $created[0]);
            config(['es-fields.' . $alias => ['title' => ['type' => 'keyword'], 'created' => ['type' => 'date']]]);
            $readers = [];
            foreach (['mapping_cache_ttl', 'mapping_cache_max_entries'] as $option) {
                $reader = new QueryBuilder($client, $alias, [$option => 0]);
                $this->assertSame(['keyword'], $reader->where('title', 'Red Fox')->get()->pluck('_id')->all());
                $readers[] = $reader;
            }

            // 模拟另一套程序直接切换别名，不经过包内的版本失效流程。
            $client->raw()->indices()->updateAliases(['body' => ['actions' => [
                ['remove' => ['index' => $created[0], 'alias' => $alias]],
                ['add' => ['index' => $created[1], 'alias' => $alias]],
            ]]]);
            $offline = new QueryBuilder($client, $alias, ['skip_bootstrap' => true]);
            $this->assertSame(1, $offline->newQuery()->where('created', ['2026-01-01', '2026-12-31'])->count());
            $this->assertSame(0, $offline->where('title', 'Red Fox')->count());
            foreach ($readers as $reader) {
                $fresh = $reader->newQuery()->where(fn ($group) => $group->where('title', 'Red Fox'));
                $this->assertStringContainsString('"match":{"title":"Red Fox"}', $fresh->toDslJson());
                $this->assertSame(['text'], $fresh->get()->pluck('_id')->all());
            }
        } finally {
            foreach ($created as $name) {
                $indices->delete($name);
            }
            QueryBuilder::clearMappingCache($alias);
        }
    }
}
