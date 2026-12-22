<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider as ServiceProvider;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use RuntimeException;

/**
 * 深度审查后的缺陷回归：结果整形、缓存失效、nested 前缀、配置归一、API 边角。
 */
class RegressionFixesTest extends TestCase
{
    private function builder(array $config = [], ?FakeEsClient $client = null): EsQueryBuilderIntegrated
    {
        return new EsQueryBuilderIntegrated($client ?? new FakeEsClient(), 'test_index', array_merge([
            'skip_bootstrap' => true,
            'cache_enabled' => false,
            'log_queries' => false,
        ], $config));
    }

    public function test_source_sort_field_does_not_shadow_es_sort_cursor(): void
    {
        $client = new FakeEsClient([], [
            'hits' => [
                'total' => ['value' => 1],
                'hits' => [
                    ['_id' => '1', '_source' => ['sort' => 99, 'status' => 1], 'sort' => [1754, '1']],
                ],
            ],
        ]);
        $builder = $this->builder([], $client);

        $items = $builder->take(1)->get();

        $this->assertSame(99, $items->first()['sort'], '_source 中的业务字段应原样保留');
        $this->assertSame([1754, '1'], $builder->getLastSortValue($items));
    }

    public function test_nested_where_null_uses_path_prefix(): void
    {
        $builder = $this->builder();
        $builder->whereNested('product_param', function ($sub) {
            $sub->whereNull('deleted_at');
        });

        $dsl = json_decode($builder->toSql(), true);
        $nested = $dsl['query']['bool']['must'][0]['nested'];

        $this->assertSame('product_param', $nested['path']);
        $this->assertSame(
            'product_param.deleted_at',
            $nested['query']['bool']['must'][0]['bool']['must_not'][0]['exists']['field']
        );
    }

    public function test_where_query_string_operator_escapes_reserved_characters(): void
    {
        $dsl = json_decode($this->builder()->where('name_cn', 'query_string', 'a+b (c)')->toSql(), true);
        $query = $dsl['query']['bool']['must'][0]['query_string']['query'];

        $this->assertNotSame('a+b (c)', $query);
        $this->assertStringContainsString('\\+', $query);
    }

    public function test_find_with_string_columns_does_not_leak_id_into_source(): void
    {
        $client = new FakeEsClient();
        $this->builder(['skip_bootstrap' => false], $client)->find(7, 'name_cn');

        $getCall = null;
        foreach ($client->calls as $call) {
            if ($call['method'] === 'get') {
                $getCall = $call;
            }
        }

        $this->assertNotNull($getCall);
        $this->assertSame(['name_cn'], $getCall['params']['_source_includes']);
    }

    public function test_count_on_field_uses_value_count_and_reads_value(): void
    {
        $client = new FakeEsClient([], [
            'hits' => ['total' => ['value' => 0], 'hits' => []],
            'aggregations' => ['count_uniqid' => ['value' => 12]],
        ]);
        $builder = $this->builder([], $client);

        $this->assertSame(12, $builder->count('uniqid'));
        $this->assertSame([], $this->readAggregations($builder), 'count 不应污染后续查询的聚合');
    }

    public function test_string_false_config_disables_cache(): void
    {
        $builder = $this->builder(['cache_enabled' => 'false']);

        $this->assertFalse($this->readConfig($builder)['cache_enabled']);
    }

    public function test_clear_index_cache_invalidates_cached_query(): void
    {
        Cache::flush();
        $client = new FakeEsClient([], [
            'hits' => [
                'total' => ['value' => 1],
                'hits' => [['_id' => '1', '_source' => ['status' => 1], 'sort' => [1]]],
            ],
        ]);

        $config = ['cache_enabled' => true, 'cache_prefix' => 'es_clear_'];
        $this->builder($config, $client)->take(5)->get();
        $before = count(array_filter($client->calls, fn ($c) => $c['method'] === 'search'));

        EsQueryBuilderIntegrated::clearIndexCache('test_index');
        $this->builder($config, $client)->take(5)->get();
        $after = count(array_filter($client->calls, fn ($c) => $c['method'] === 'search'));

        $this->assertSame($before + 1, $after, '清缓存后必须回源');
    }

    public function test_partial_page_is_not_cached_as_full_result(): void
    {
        Cache::flush();
        $client = new FakeEsClient([], [
            'hits' => [
                'total' => ['value' => 50], // 总量远大于本页
                'hits' => [['_id' => '1', '_source' => ['status' => 1], 'sort' => [1]]],
            ],
        ]);
        $config = ['cache_enabled' => true, 'cache_prefix' => 'es_partial_'];

        $this->builder($config, $client)->cacheFullResult(true)->take(1)->get();

        $second = $this->builder($config, $client)->cacheFullResult(true)->skip(10)->take(1);
        $second->get();

        $searchCalls = count(array_filter($client->calls, fn ($c) => $c['method'] === 'search'));
        $this->assertSame(2, $searchCalls, '非完整结果集不得被当作全量缓存复用');
    }

    public function test_paginate_beyond_max_result_window_throws(): void
    {
        $this->expectException(RuntimeException::class);

        $client = new FakeEsClient([], [], 100000);
        $this->builder([
            'max_result_window' => 10000,
            'throw_exceptions' => true,
        ], $client)->paginate(100, 500);
    }

    public function test_clear_search_after_resets_cursor(): void
    {
        $client = new FakeEsClient();
        $builder = $this->builder([], $client);
        $builder->orderBy('id')->take(10)->searchAfter([5])->clearSearchAfter()->get();

        $params = null;
        foreach ($client->calls as $call) {
            if ($call['method'] === 'search') {
                $params = $call['params'];
            }
        }

        $this->assertNotNull($params);
        $this->assertArrayNotHasKey('search_after', $params['body']);
    }

    public function test_minimum_should_match_normalization_keeps_cache_key_stable(): void
    {
        $builder = $this->builder(['cache_enabled' => true, 'cache_prefix' => 'es_msm_']);
        $builder->orWhere('status', 1)->take(5);

        $before = $this->readCacheKey($builder);
        $builder->get();
        $after = $this->readCacheKey($builder);

        $this->assertSame($before, $after, 'msm 归一不得写回 dsl 造成缓存键漂移');
        $dsl = json_decode($builder->toSql(), true);
        $this->assertSame(1, $dsl['query']['bool']['minimum_should_match'], 'toSql 仍应展示实际下发的 msm');
    }

    public function test_cache_ttl_config_drives_default_strategy(): void
    {
        $builder = $this->builder(['cache_ttl' => 100, 'cache_strategy' => 'default']);

        $ttl = (function () {
            return $this->determineCacheTTL();
        })->call($builder);

        $this->assertSame(600, $ttl, '简单查询为 cache_ttl 的 6 倍');
    }

    public function test_like_targets_keyword_subfield_for_text_field(): void
    {
        EsQueryBuilderIntegrated::clearMappingCache();
        $mapping = [
            'test_index' => [
                'mappings' => [
                    'properties' => [
                        'uniqid' => [
                            'type' => 'text',
                            'fields' => ['keyword' => ['type' => 'keyword']],
                        ],
                    ],
                ],
            ],
        ];
        $builder = $this->builder(['skip_bootstrap' => false], new FakeEsClient($mapping));

        $dsl = json_decode($builder->where('uniqid', 'like', 'P-%')->toSql(), true);

        $this->assertSame(['uniqid.keyword' => 'P-*'], $dsl['query']['bool']['must'][0]['wildcard']);
    }

    public function test_hits_without_source_do_not_error(): void
    {
        $client = new FakeEsClient([], [
            'hits' => ['total' => ['value' => 1], 'hits' => [['_id' => '3', 'sort' => [3]]]],
        ]);

        $items = $this->builder([], $client)->take(1)->get();

        $this->assertSame('3', $items->first()['_id']);
        $this->assertSame([3], $items->first()['_sort']);
    }

    public function test_e2e_index_body_matches_examples_mapping(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/scripts/e2e-fixtures.php';

        $json = json_decode(file_get_contents($root . '/examples/es/index-mapping.json'), true);

        $this->assertSame(
            $json,
            e2e_product_index_body(),
            'E2E index body 与 examples/es/index-mapping.json 必须一致，否则示例与联调会各说各话'
        );
    }

    public function test_service_provider_applies_index_prefix_once(): void
    {
        $this->assertSame('app_products', ServiceProvider::resolveIndexName('products', 'app_'));
        $this->assertSame('app_products', ServiceProvider::resolveIndexName('app_products', 'app_'));
        $this->assertSame('products', ServiceProvider::resolveIndexName('products', ''));
    }

    private function readCacheKey(EsQueryBuilderIntegrated $builder): string
    {
        return (function () {
            return $this->generateCacheKey();
        })->call($builder);
    }

    private function readConfig(EsQueryBuilderIntegrated $builder): array
    {
        return (function () {
            return $this->config;
        })->call($builder);
    }

    private function readAggregations(EsQueryBuilderIntegrated $builder): array
    {
        return (function () {
            return $this->aggregations;
        })->call($builder);
    }
}
