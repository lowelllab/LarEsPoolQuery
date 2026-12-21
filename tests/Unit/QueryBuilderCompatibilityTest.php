<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;

class QueryBuilderCompatibilityTest extends TestCase
{
    public function test_container_resolves_both_entries_with_independent_query_state(): void
    {
        $this->app->instance(EsClientInterface::class, new FakeEsClient());
        config([
            'elasticsearch.default_index' => 'products',
            'elasticsearch.prefix' => 'store_',
            'elasticsearch.query_builder.skip_bootstrap' => true,
        ]);

        $legacy = $this->app->make(EsQueryBuilderIntegrated::class);
        $query = $this->app->make(QueryBuilder::class);
        $this->assertInstanceOf(EsQueryBuilderIntegrated::class, $legacy);
        $this->assertInstanceOf(QueryBuilder::class, $query);
        $this->assertSame('store_products', $legacy->getCurrentIndex());
        $this->assertSame($legacy->getCurrentIndex(), $query->getCurrentIndex());
        $legacy->orderBy('id')->take(10);
        $this->assertSame([], $query->getSort());
        $this->assertSame(0, $query->getLimit());
    }

    public function test_typed_legacy_callbacks_keep_nested_prefix_and_mapping_without_bootstrapping(): void
    {
        $client = new FakeEsClient();
        $legacy = new EsQueryBuilderIntegrated($client, 'products', ['skip_bootstrap' => true]);
        $legacy->loadFieldMapping([
            'products' => ['mappings' => ['properties' => [
                'variants' => ['type' => 'nested', 'properties' => ['sku' => ['type' => 'keyword']]],
            ]]],
        ]);
        $legacy->whereNested('variants', function (EsQueryBuilderIntegrated $variants) {
            $variants->where(function (EsQueryBuilderIntegrated $group) {
                $group->orWhere('sku', 'A')->orWhere('variants.sku', 'B');
            });
        });

        $dsl = json_decode($legacy->toSql(), true);
        $nested = $dsl['query']['bool']['must'][0]['nested'];
        $this->assertSame('variants', $nested['path']);
        $this->assertSame([
            ['term' => ['variants.sku' => 'A']],
            ['term' => ['variants.sku' => 'B']],
        ], $nested['query']['bool']['must'][0]['bool']['should']);
        $this->assertSame([], $client->calls);
    }

    public function test_new_query_preserves_the_entry_type_and_inherits_only_mapping_and_configuration(): void
    {
        foreach ([EsQueryBuilderIntegrated::class, QueryBuilder::class] as $entry) {
            $client = new FakeEsClient();
            $parent = new $entry($client, 'products', ['skip_bootstrap' => true, 'force_minimum_should_match' => false]);
            $parent->loadFieldMapping($client->getMapping([]))->where('status', 1)->orderBy('uniqid')->take(2);
            $client->calls = [];

            $child = $parent->newQuery();
            $this->assertSame($entry, $child::class);
            $this->assertSame('products', $child->getCurrentIndex());
            $this->assertSame([], $child->getSort());
            $this->assertSame(0, $child->getLimit());
            $bool = json_decode($child->orWhere('uniqid', 'P-1')->toSql(), true)['query']['bool'];
            $this->assertArrayNotHasKey('must', $bool);
            $this->assertSame([['term' => ['uniqid' => 'P-1']]], $bool['should']);
            $this->assertArrayNotHasKey('minimum_should_match', $bool);
            $this->assertSame([], $client->calls);
        }
    }

    public function test_legacy_subclass_can_customize_requests_without_requiring_its_constructor_in_closures(): void
    {
        $client = new FakeEsClient();
        $query = new class('tenant-1', $client) extends EsQueryBuilderIntegrated {
            public function __construct(private string $routing, EsClientInterface $client)
            {
                parent::__construct($client, 'products', ['skip_bootstrap' => true]);
            }

            protected function buildParams(bool $count = false): array
            {
                return parent::buildParams($count) + ['routing' => $this->routing];
            }
        };

        $query->where(fn (EsQueryBuilderIntegrated $group) => $group->where('status', 1))->get();
        $this->assertSame('tenant-1', $client->calls[0]['params']['routing']);
    }

    public function test_entries_share_mapping_and_full_result_caches_and_invalidate_each_other(): void
    {
        $index = 'compatibility_products';
        $config = ['cache_enabled' => true, 'cache_prefix' => 'compatibility_'];
        $client = new FakeEsClient([], ['hits' => [
            'total' => ['value' => 2],
            'hits' => [['_id' => 'A', '_source' => []], ['_id' => 'B', '_source' => []]],
        ]]);
        try {
            $legacy = new EsQueryBuilderIntegrated($client, $index, $config);
            $legacy->where('status', 1)->cacheFullResult()->take(2)->get();
            $client->calls = [];

            $query = new QueryBuilder($client, $index, $config);
            $slice = $query->where('status', 1)->skip(1)->take(1)->get();
            $this->assertSame(['B'], $slice->pluck('_id')->all());
            $this->assertSame(['info'], array_column($client->calls, 'method'));

            QueryBuilder::clearMappingCache($index);
            QueryBuilder::clearIndexCache($index);
            $client->calls = [];
            (new EsQueryBuilderIntegrated($client, $index, $config))->where('status', 1)->take(2)->get();
            $this->assertSame(['info', 'getMapping', 'search'], array_column($client->calls, 'method'));
        } finally {
            QueryBuilder::clearMappingCache($index);
        }
    }
}
