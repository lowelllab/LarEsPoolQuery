<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Throwable;

final class AliasFilterSwitchTest extends TestCase
{
    public function test_switch_preserves_filter_objects_lists_and_routing_and_keeps_binding_on_rejection(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $client = $this->app->make(EsClientInterface::class);
        $aliases = $this->app->make(AliasManager::class);
        $prefix = 'lowell_esqb_test_filter_switch_' . bin2hex(random_bytes(6));
        $old = new IntegrationIndex($client, $prefix . '_old');
        $next = new IntegrationIndex($client, $prefix . '_next');
        try {
            $old->recreate();
            $next->recreate();
            $next->bulkIndex([['id' => 1, 'group' => 'a'], ['id' => 2, 'group' => 'b']]);
            $alias = $prefix . '_all';
            $aliases->add($alias, $old->name(), ['filter' => ['match_all' => (object) []]]);
            $aliases->switchTo($alias, $next->name());
            $this->assertSame([$next->name()], $aliases->indexesFor($alias));
            $this->assertSame(2, (new QueryBuilder($client, $alias))->count());

            $alias = $prefix . '_restricted';
            $aliases->add($alias, $old->name(), [
                'routing' => 'a',
                'filter' => ['bool' => [
                    'filter' => [['match_all' => (object) []], ['term' => ['group' => 'a']]],
                    'must_not' => [['match_none' => (object) []], ['terms' => ['group' => []]]],
                    'should' => [],
                ]],
            ]);
            $before = $aliases->get($alias)[$old->name()]['aliases'][$alias];
            $aliases->switchTo($alias, $next->name());
            $this->assertSame([$next->name()], $aliases->indexesFor($alias));
            $this->assertSame($before, $aliases->get($alias)[$next->name()]['aliases'][$alias]);
            $this->assertSame(['a'], (new QueryBuilder($client, $alias))->get()->pluck('group')->all());

            try {
                $aliases->switchTo($alias, $old->name(), ['filter' => ['invalid_query' => (object) []]]);
                $this->fail('Elasticsearch must reject an invalid replacement filter.');
            } catch (Throwable $error) {
                $this->assertSame(400, $error->getCode());
            }
            $this->assertSame([$next->name()], $aliases->indexesFor($alias));
            $this->assertSame($before, $aliases->get($alias)[$next->name()]['aliases'][$alias]);
        } finally {
            $next->delete();
            $old->delete();
            QueryBuilder::clearMappingCache($next->name());
            QueryBuilder::clearMappingCache($old->name());
        }
    }
}
