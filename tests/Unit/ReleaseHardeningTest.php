<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Lowell\EsQueryBuilder\Util\EsQueryString;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 上线前加固：like/not like 字段一致性、分页缓存键泄漏、非法列表值拦截，
 * 以及此前零覆盖的公开方法。
 */
class ReleaseHardeningTest extends TestCase
{
    private function textWithKeywordMapping(): array
    {
        return [
            'test_index' => [
                'mappings' => [
                    'properties' => [
                        'name_cn' => [
                            'type' => 'text',
                            'fields' => ['keyword' => ['type' => 'keyword']],
                        ],
                        'status' => ['type' => 'integer'],
                        'created_at' => ['type' => 'date'],
                    ],
                ],
            ],
        ];
    }

    private function builder(array $config = [], ?FakeEsClient $client = null): EsQueryBuilderIntegrated
    {
        EsQueryBuilderIntegrated::clearMappingCache();

        return new EsQueryBuilderIntegrated(
            $client ?? new FakeEsClient($this->textWithKeywordMapping()),
            'test_index',
            array_merge([
                'skip_bootstrap' => false,
                'cache_enabled' => false,
                'log_queries' => false,
            ], $config)
        );
    }

    // ---- like / not like 字段一致性 ----

    public function test_not_like_targets_the_same_field_as_like(): void
    {
        $like = json_decode($this->builder()->where('name_cn', 'like', 'abc')->toSql(), true);
        $notLike = json_decode($this->builder()->where('name_cn', 'not like', 'abc')->toSql(), true);

        $likeField = array_key_first($like['query']['bool']['must'][0]['wildcard']);
        $notLikeField = array_key_first(
            $notLike['query']['bool']['must'][0]['bool']['must_not']['wildcard']
        );

        $this->assertSame('name_cn.keyword', $likeField);
        $this->assertSame($likeField, $notLikeField, 'not like 必须与 like 打在同一字段，否则排除不掉任何文档');
    }

    public function test_not_like_keeps_raw_field_when_keyword_preference_disabled(): void
    {
        $dsl = json_decode(
            $this->builder(['like_prefers_keyword_subfield' => false])
                ->where('name_cn', 'not like', 'abc')
                ->toSql(),
            true
        );

        $this->assertSame(
            'name_cn',
            array_key_first($dsl['query']['bool']['must'][0]['bool']['must_not']['wildcard'])
        );
    }

    public function test_not_like_escapes_wildcard_metacharacters(): void
    {
        $dsl = json_decode($this->builder()->where('name_cn', 'not like', 'a*b%')->toSql(), true);

        $this->assertSame(
            'a\\*b*',
            $dsl['query']['bool']['must'][0]['bool']['must_not']['wildcard']['name_cn.keyword']
        );
    }

    // ---- 分页不得写入无人读取的缓存键 ----

    /**
     * @return list<string>
     */
    private function cacheKeys(): array
    {
        $store = Cache::getStore();
        if (!method_exists($store, 'all')) {
            $this->markTestSkipped('当前 Cache store 无法枚举键');
        }

        return array_keys($store->all());
    }

    private function paginateOnce(): LengthAwarePaginator
    {
        $client = new FakeEsClient($this->textWithKeywordMapping(), [
            'hits' => [
                'total' => ['value' => 1, 'relation' => 'eq'],
                'hits' => [
                    ['_id' => 'a1', '_source' => ['name_cn' => 'x'], 'sort' => [123, 'a1']],
                ],
            ],
        ], 1);

        return $this->builder([], $client)->orderBy('name_cn')->paginate(10);
    }

    public function test_paginate_does_not_write_orphan_last_sort_cache_key(): void
    {
        Cache::flush();

        $this->paginateOnce();

        $orphans = array_values(array_filter(
            $this->cacheKeys(),
            static fn (string $key): bool => str_starts_with($key, 'es_last_sort_')
        ));

        $this->assertSame([], $orphans, 'es_last_sort_* 全库无人读取，不应写入缓存');
    }

    public function test_paginate_writes_nothing_to_cache_when_cache_disabled(): void
    {
        Cache::flush();

        $this->paginateOnce();

        $this->assertSame([], $this->cacheKeys(), 'cache_enabled=false 时分页不应产生任何缓存键');
    }

    public function test_paginate_still_exposes_last_sort_cursor(): void
    {
        $paginator = $this->paginateOnce();

        $this->assertSame([123, 'a1'], $paginator->last_sort);
        $this->assertStringNotContainsString('last_sort', urldecode($paginator->url(2)));
    }

    // ---- 非法列表值拦截 ----

    public function test_match_with_list_value_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not accept a list value');

        $this->builder()->where('name_cn', 'match', ['a', 'b']);
    }

    public function test_equals_with_list_value_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder()->where('status', '=', [1, 2]);
    }

    public function test_where_in_still_accepts_list_value(): void
    {
        $dsl = json_decode($this->builder()->whereIn('status', [1, 2, 3])->toSql(), true);

        $this->assertSame(['status' => [1, 2, 3]], $dsl['query']['bool']['must'][0]['terms']);
    }

    public function test_where_between_still_accepts_list_value(): void
    {
        $dsl = json_decode($this->builder()->whereBetween('status', [1, 9])->toSql(), true);

        $this->assertSame(['gte' => 1, 'lte' => 9], $dsl['query']['bool']['must'][0]['range']['status']);
    }

    public function test_date_equality_still_accepts_range_pair(): void
    {
        $dsl = json_decode(
            $this->builder()->where('created_at', '=', ['2026-01-01', '2026-12-31'])->toSql(),
            true
        );

        $this->assertSame(
            ['gte' => '2026-01-01', 'lte' => '2026-12-31'],
            $dsl['query']['bool']['must'][0]['range']['created_at']
        );
    }

    public function test_match_still_accepts_associative_options_array(): void
    {
        $dsl = json_decode(
            $this->builder()->whereMatch('name_cn', '沙发', 'and')->toSql(),
            true
        );

        $this->assertSame(
            ['query' => '沙发', 'operator' => 'and'],
            $dsl['query']['bool']['must'][0]['match']['name_cn']
        );
    }

    // ---- whereArray ----

    public function test_where_array_handles_key_value_conditions(): void
    {
        $dsl = json_decode(
            $this->builder()->whereArray(['status' => 1], 'must', 'term')->toSql(),
            true
        );

        $this->assertSame(['status' => 1], $dsl['query']['bool']['must'][0]['term']);
    }

    public function test_where_array_handles_triple_form(): void
    {
        $dsl = json_decode(
            $this->builder()->whereArray(['c1' => ['status', '>', 5]], 'must')->toSql(),
            true
        );

        $this->assertSame(['gt' => 5], $dsl['query']['bool']['must'][0]['range']['status']);
    }

    public function test_where_array_preserves_non_empty_keyed_in_lists(): void
    {
        foreach ([[0], [1, 2], [1, 2, 3], [1, 2, 3, 4]] as $values) {
            $dsl = json_decode($this->builder()->whereArray(['status' => $values], 'filter', 'in')->toSql(), true);

            $this->assertSame([['terms' => ['status' => $values]]], $dsl['query']['bool']['filter']);
        }
    }

    public function test_where_array_preserves_operator_like_strings_in_lists_and_accepts_positional_triples(): void
    {
        $values = ['status', 'term', 'active'];
        $dsl = json_decode($this->builder()->whereArray([
            'name_cn.keyword' => $values,
            ['status', 'term', 0],
        ], 'filter', 'NOT IN')->toSql(), true);

        $this->assertSame([
            ['bool' => ['must_not' => ['terms' => ['name_cn.keyword' => $values]]]],
            ['term' => ['status' => 0]],
        ], $dsl['query']['bool']['filter']);
    }

    public static function invalidArrayConditions(): array
    {
        return [
            'malformed labelled triple' => [['c1' => ['status', 5, 'v']]],
            'missing field' => [[['', 'term', 1]]],
            'missing operator' => [[['status', ' ', 1]]],
            'null value' => [[['status', '=', null]]],
            'null field value' => [['status' => null]],
            'in requires a list' => [[['status', 'in', 1]]],
            'in requires a non-empty list' => [['status' => []], 'in'],
            'short positional triple' => [[['status', '=']], 'in'],
            'scalar positional condition' => [[1]],
            'three values for between' => [['status' => ['status', 'term', 1]], 'between'],
        ];
    }

    #[DataProvider('invalidArrayConditions')]
    public function test_where_array_rejects_invalid_conditions(array $conditions, string $operator = 'match'): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->whereArray($conditions, 'filter', $operator);
    }

    public function test_where_array_does_not_mistake_three_key_options_array_for_a_triple(): void
    {
        $dsl = json_decode(
            $this->builder()->whereArray(
                ['name_cn' => ['query' => '沙发', 'operator' => 'and', 'boost' => 2]],
                'must',
                'match'
            )->toSql(),
            true
        );

        $this->assertSame(
            ['query' => '沙发', 'operator' => 'and', 'boost' => 2],
            $dsl['query']['bool']['must'][0]['match']['name_cn']
        );
    }

    public function test_where_array_rejects_list_value_for_scalar_operator(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder()->whereArray(['name_cn' => ['a', 'b']]);
    }

    // ---- 非法条件必须在构建期失败，不得静默丢弃 ----

    public function test_unsupported_operator_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported operator');

        $this->builder()->where('status', 'nonsense_operator', 1);
    }

    public function test_between_with_wrong_arity_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder()->whereBetween('status', [1, 2, 3]);
    }

    public function test_dis_max_with_scalar_value_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder()->where('name_cn', 'dis_max', 'not-an-array');
    }

    public function test_unknown_bool_clause_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown bool clause');

        $this->builder()->where('status', '=', 1, 'shoud');
    }

    // ---- query_string 转义 ----

    public function test_query_string_escape_neutralises_boolean_keywords(): void
    {
        $this->assertSame('not foo', EsQueryString::escapeQueryString('NOT foo'));
        $this->assertSame('foo or bar', EsQueryString::escapeQueryString('foo OR bar'));
        $this->assertSame('foo and bar', EsQueryString::escapeQueryString('foo AND bar'));
        $this->assertSame('1 to 9', EsQueryString::escapeQueryString('1 TO 9'));
    }

    public function test_query_string_escape_keeps_words_containing_keywords(): void
    {
        $this->assertSame('DOOR NORTH ANDES', EsQueryString::escapeQueryString('DOOR NORTH ANDES'));
    }

    public function test_query_string_escape_still_escapes_reserved_characters(): void
    {
        $this->assertSame('a\\:b', EsQueryString::escapeQueryString('a:b'));
        $this->assertSame('\\*', EsQueryString::escapeQueryString('*'));
    }

    // ---- 此前零覆盖的公开方法 ----

    public function test_add_script_field_is_sent_in_body(): void
    {
        $script = ['source' => "doc['status'].value * 2", 'lang' => 'painless'];
        $client = new FakeEsClient($this->textWithKeywordMapping());
        $builder = $this->builder([], $client);

        $builder->addScriptField('doubled', $script)->take(1)->get();

        $search = array_values(array_filter($client->calls, static fn ($c) => $c['method'] === 'search'));
        $this->assertSame(
            ['doubled' => ['script' => $script]],
            $search[0]['params']['body']['script_fields']
        );
    }

    public function test_health_checks_report_reachable_cluster(): void
    {
        $builder = $this->builder(['skip_bootstrap' => false]);

        $this->assertTrue($builder->checkESHealth());
        $this->assertTrue($builder->getHealth());
    }

    public function test_auto_paginate_returns_paginator_for_shallow_page(): void
    {
        $client = new FakeEsClient($this->textWithKeywordMapping(), [
            'hits' => [
                'total' => ['value' => 2, 'relation' => 'eq'],
                'hits' => [
                    ['_id' => 'a1', '_source' => ['name_cn' => 'x'], 'sort' => [1]],
                    ['_id' => 'a2', '_source' => ['name_cn' => 'y'], 'sort' => [2]],
                ],
            ],
        ], 2);

        $paginator = $this->builder([], $client)->orderBy('name_cn')->autoPaginate(15);

        $this->assertInstanceOf(LengthAwarePaginator::class, $paginator);
        $this->assertSame(2, $paginator->total());
        $this->assertCount(2, $paginator->items());
    }

    public function test_scroll_paginate_opens_scroll_context_on_first_page(): void
    {
        $client = new FakeEsClient($this->textWithKeywordMapping(), [
            '_scroll_id' => 'scroll-1',
            'hits' => [
                'total' => ['value' => 1],
                'hits' => [['_id' => 'a1', '_source' => ['name_cn' => 'x'], 'sort' => [1]]],
            ],
        ], 1);

        $paginator = $this->builder([], $client)->orderBy('name_cn')->scrollPaginate(10);

        $search = array_values(array_filter($client->calls, static fn ($c) => $c['method'] === 'search'));
        $this->assertSame('1m', $search[0]['params']['scroll']);
        $this->assertTrue($search[0]['params']['body']['track_total_hits']);
        $this->assertSame('clearScroll', $client->calls[array_key_last($client->calls)]['method']);
        $this->assertNull($paginator->scroll_token);
        $this->assertFalse(session()->has('es_scroll_id'));
        $this->assertSame(1, $paginator->total());
    }

    public function test_scroll_paginate_rejects_page_jumps_under_session_storage(): void
    {
        $client = new FakeEsClient($this->textWithKeywordMapping(), [
            '_scroll_id' => 'scroll-1',
            'hits' => ['total' => ['value' => 100], 'hits' => []],
        ], 100);

        request()->merge(['page' => 5]);

        $this->expectException(\RuntimeException::class);
        $this->builder([], $client)->orderBy('name_cn')->scrollPaginate(10);
    }

    public function test_clear_scroll_releases_context(): void
    {
        $client = new FakeEsClient($this->textWithKeywordMapping());

        $this->assertTrue($this->builder([], $client)->clearScroll('scroll-1'));

        $cleared = array_values(array_filter($client->calls, static fn ($c) => $c['method'] === 'clearScroll'));
        $this->assertSame('scroll-1', $cleared[0]['params']['scroll_id']);
    }
}
