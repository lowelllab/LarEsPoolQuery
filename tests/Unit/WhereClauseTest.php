<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;

class WhereClauseTest extends TestCase
{
    private function builder(array $mapping = []): EsQueryBuilderIntegrated
    {
        return new EsQueryBuilderIntegrated(new FakeEsClient($mapping), 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => false,
            'force_minimum_should_match' => true,
            'log_queries' => false,
        ]);
    }

    public function test_or_where_two_args_is_not_dropped(): void
    {
        $dsl = json_decode($this->builder()->orWhere('status', 1)->toSql(), true);
        $this->assertNotEmpty($dsl['query']['bool']['should']);
        $clause = $dsl['query']['bool']['should'][0];
        $this->assertTrue(isset($clause['term']['status']) || isset($clause['match']['status']));
    }

    public function test_or_where_null_exists(): void
    {
        $dsl = json_decode($this->builder()->orWhereNull('deleted_at')->toSql(), true);
        $this->assertArrayHasKey('should', $dsl['query']['bool']);
        $this->assertNotEmpty($dsl['query']['bool']['should']);
    }

    public function test_only_should_forces_minimum_should_match(): void
    {
        $builder = $this->builder()->orWhere('status', 1)->minimumShouldMatch(0);
        $builder->take(1)->get();
        $dsl = json_decode($builder->toSql(), true);
        $this->assertSame(1, $dsl['query']['bool']['minimum_should_match']);
    }

    public function test_like_escapes_wildcard_metacharacters(): void
    {
        $dsl = json_decode($this->builder()->where('name_cn', 'like', 'a*b%')->toSql(), true);
        $value = $dsl['query']['bool']['must'][0]['wildcard']['name_cn'];
        $this->assertSame('a\\*b*', $value);
    }

    public function test_keyword_subfield_mapping_uses_term_default(): void
    {
        EsQueryBuilderIntegrated::clearMappingCache();
        $mapping = [
            'test_index' => [
                'mappings' => [
                    'properties' => [
                        'uniqid' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => ['type' => 'keyword'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $client = new FakeEsClient($mapping);
        $builder = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => false,
            'cache_enabled' => false,
            'log_queries' => false,
        ]);
        $dsl = json_decode($builder->where('uniqid.keyword', 'abc')->toSql(), true);
        $this->assertEquals(['term' => ['uniqid.keyword' => 'abc']], $dsl['query']['bool']['must'][0]);
    }

    public function test_closure_subbuilder_skips_extra_mapping_calls(): void
    {
        EsQueryBuilderIntegrated::clearMappingCache();
        $client = new FakeEsClient();
        $builder = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => false,
            'cache_enabled' => false,
            'log_queries' => false,
        ]);
        $mappingCalls = count(array_filter($client->calls, fn ($c) => $c['method'] === 'getMapping'));
        $builder->where(function ($q) {
            $q->where('status', 1);
        });
        $mappingCallsAfter = count(array_filter($client->calls, fn ($c) => $c['method'] === 'getMapping'));
        $this->assertSame($mappingCalls, $mappingCallsAfter);
    }
}
