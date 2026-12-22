<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class NewQueryScopeTest extends TestCase
{
    public function test_fresh_query_keeps_subclass_scope_but_not_previous_execution_state(): void
    {
        $client = new FakeEsClient();
        $parent = new class('a', $client) extends EsQueryBuilderIntegrated {
            public int $fragments = 0;

            public function __construct(private readonly string $tenant, EsClientInterface $client)
            {
                parent::__construct($client, 'test_index', [
                    'cache_scope' => 'tenant-' . $tenant, 'cache_enabled' => false, 'cache_ttl' => 42,
                ]);
            }

            protected function createChildQuery(array $config): EsQueryBuilderIntegrated
            {
                ++$this->fragments;
                return parent::createChildQuery($config);
            }

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['routing'] = $this->tenant;
                $params['body']['query']['bool']['filter'][] = ['term' => ['tenant' => $this->tenant]];
                return $params;
            }

            public function cacheOptions(): array
            {
                return [$this->config['cache_scope'], $this->useCache, $this->cacheTTL,
                    $this->cacheStrategy, $this->cacheFullResult, $this->version];
            }
        };
        $initial = $parent->cacheOptions();
        $parent->aggregate('max', 'price', 'maximum');
        $parent->select('status as original')->where('status', 1)->distinct('price')
            ->orderBy('price')->searchAfter([12])->take(2)->preference('original')
            ->withCache()->cacheTTL(600)->cacheStrategy('short')->cacheFullResult()->setVersion('2');
        $before = $parent->toDslJson();
        $client->calls = [];

        $fresh = $parent->newQuery();
        $this->assertNotSame($parent, $fresh);
        $this->assertSame($parent::class, $fresh::class);
        $this->assertSame($initial, $fresh->cacheOptions());
        $this->assertSame([], $client->calls);
        $fresh->get();
        $fresh->count();
        $this->assertSame(['search', 'count'], array_column($client->calls, 'method'));
        foreach ($client->calls as $call) {
            $this->assertSame('a', $call['params']['routing']);
            $this->assertSame(['query' => ['bool' => ['filter' => [['term' => ['tenant' => 'a']]]]]], $call['params']['body']);
            $this->assertArrayNotHasKey('_source', $call['params']);
            $this->assertArrayNotHasKey('_source', $call['params']['body']);
            $this->assertArrayNotHasKey('size', $call['params']);
            $this->assertArrayNotHasKey('preference', $call['params']);
        }
        $this->assertSame(0, $parent->fragments);
        $fresh->where(function (EsQueryBuilderIntegrated $group) use ($fresh) {
            $this->assertSame($fresh::class, $group::class);
            $group->where('status', 0);
        });
        $this->assertSame(1, $fresh->fragments);
        $this->assertSame(1, substr_count($fresh->toDslJson(), '"tenant":"a"'));
        $this->assertCount(2, $client->calls);
        $this->assertSame($before, $parent->toDslJson());
    }

    public function test_new_query_switches_to_the_target_mapping_without_bootstrapping_closures(): void
    {
        $client = new class extends FakeEsClient {
            public function getMapping(array $params): array
            {
                $this->calls[] = ['method' => 'getMapping', 'params' => $params];
                $sku = $params['index'] === 'source'
                    ? ['type' => 'keyword']
                    : ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]];
                return [$params['index'] => ['mappings' => ['properties' => ['sku' => $sku]]]];
            }
        };
        $parent = new QueryBuilder($client, 'source');
        $client->calls = [];
        $fresh = $parent->skip(4)->newQuery()->from('target');
        $fresh->where(fn (QueryBuilder $group) => $group->where('sku', 'like', 'ABC%'))->get();

        $this->assertSame(['getMapping', 'search'], array_column($client->calls, 'method'));
        $this->assertSame(['index' => 'target'], $client->calls[0]['params']);
        $this->assertSame('target', $client->calls[1]['params']['index']);
        $this->assertArrayNotHasKey('from', $client->calls[1]['params']);
        $this->assertStringContainsString('"sku.keyword":"ABC*"', $fresh->toDslJson());
        $this->assertSame('source', $parent->getCurrentIndex());
    }
}
