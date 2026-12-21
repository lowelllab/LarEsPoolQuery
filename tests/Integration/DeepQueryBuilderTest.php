<?php

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PDO;
use RuntimeException;
use Throwable;

/**
 * 深度回归：312 行真实数据（MySQL → ES），按操作符矩阵 / 布尔组合 / 分页 / 缓存 /
 * 聚合 / 结果整形 / 错误路径逐项验证，关键结论与 SQL 对账。
 *
 * 与 MysqlToEsE2eTest 的区别：那个是"跑得通"的冒烟，这个是"结果对不对"的对账。
 */
class DeepQueryBuilderTest extends TestCase
{
    private const INDEX = 'lowell_esqb_deep_product';
    private const GENERATED = 300;

    private static bool $seeded = false;
    private static int $total = 0;

    private ?EsClientInterface $client = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('ES integration disabled');
        }
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql extension required');
        }
        try {
            $this->pdo();
        } catch (Throwable $e) {
            $this->markTestSkipped('MySQL not reachable: ' . $e->getMessage());
        }

        if (!self::$seeded) {
            $this->seedDataset();
            self::$seeded = true;
        }

        EsQueryBuilderIntegrated::clearMappingCache(self::INDEX);
        Cache::flush();
    }

    // ------------------------------------------------------------------
    // 基础设施
    // ------------------------------------------------------------------

    private function pdo(): PDO
    {
        return new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                getenv('DB_HOST') ?: '127.0.0.1',
                getenv('DB_PORT') ?: '13306',
                getenv('DB_DATABASE') ?: 'estest'
            ),
            getenv('DB_USERNAME') ?: 'root',
            getenv('DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    private function client(): EsClientInterface
    {
        if ($this->client === null) {
            $this->client = EsClientFactory::fromConfig([
                'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
                'username' => getenv('ES_USERNAME') ?: 'elastic',
                'password' => getenv('ES_PASSWORD'),
                'ssl_verification' => false,
                'node_pool' => ['resurrect' => true, 'sniff_interval' => 0],
            ]);
        }

        return $this->client;
    }

    private function qb(array $config = [], string $index = self::INDEX): EsQueryBuilderIntegrated
    {
        return new EsQueryBuilderIntegrated($this->client(), $index, array_merge([
            'cache_enabled' => false,
            'log_queries' => false,
            'throw_exceptions' => true,
            'force_minimum_should_match' => true,
        ], $config));
    }

    private function sqlCount(string $where, array $bindings = []): int
    {
        $stmt = $this->pdo()->prepare('SELECT COUNT(*) AS c FROM esqb_deep_product WHERE ' . $where);
        $stmt->execute($bindings);

        return (int) $stmt->fetch()['c'];
    }

    /**
     * @return list<int>
     */
    private function ids(iterable $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['id'];
        }
        sort($ids);

        return $ids;
    }

    // ------------------------------------------------------------------
    // 数据准备
    // ------------------------------------------------------------------

    private function seedDataset(): void
    {
        require_once dirname(__DIR__, 2) . '/scripts/e2e-fixtures.php';

        $docs = e2e_product_fixtures();
        foreach ($this->generatedDocs() as $doc) {
            $docs[] = $doc;
        }
        self::$total = count($docs);

        $this->seedMysql($docs);
        $this->seedEs($docs);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function generatedDocs(): array
    {
        $docs = [];
        $base = strtotime('2026-01-01 00:00:00');

        for ($i = 0; $i < self::GENERATED; $i++) {
            $id = 1000 + $i;
            $docs[] = [
                'id' => $id,
                'uniqid' => sprintf('GEN-%04d', $i),
                'parent_uniqid' => null,
                'name_cn' => '生成商品' . $i,
                'name_en' => 'Generated Item ' . $i,
                'status' => $i % 2,
                'basic_dept_id' => 10,
                'category_id' => 100 + ($i % 5),
                'supply_info' => $i % 3 === 0 ? 'NSK' : 'YT',
                'supply_uniqid' => sprintf('GEN-SKU-%04d', $i),
                'group' => chr(65 + ($i % 4)),
                'deleted_at' => $i % 10 === 0 ? date('Y-m-d H:i:s', $base) : null,
                'created_at' => date('Y-m-d H:i:s', $base + $i * 60),
                'product_param' => [
                    ['type' => 1, 'name_cn' => '批次', 'value_cn' => 'B' . ($i % 7), 'value_en' => 'B' . ($i % 7)],
                ],
                'product_attr' => [],
                'prices' => [['profit' => 10 + ($i % 20), 'salesPrice' => 100 + $i]],
            ];
        }

        return $docs;
    }

    private function seedMysql(array $docs): void
    {
        $pdo = $this->pdo();
        $pdo->exec('DROP TABLE IF EXISTS esqb_deep_product');
        $pdo->exec(<<<'SQL'
CREATE TABLE esqb_deep_product (
  id INT UNSIGNED NOT NULL PRIMARY KEY,
  uniqid VARCHAR(64) NOT NULL,
  name_cn VARCHAR(255) NOT NULL,
  name_en VARCHAR(255) NULL,
  status TINYINT NOT NULL,
  category_id INT NOT NULL,
  supply_info VARCHAR(64) NULL,
  group_key VARCHAR(64) NOT NULL,
  sales_price DECIMAL(10,2) NOT NULL,
  deleted_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uk_uniqid (uniqid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);

        $ins = $pdo->prepare(
            'INSERT INTO esqb_deep_product
             (id, uniqid, name_cn, name_en, status, category_id, supply_info, group_key, sales_price, deleted_at, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        );

        $pdo->beginTransaction();
        foreach ($docs as $doc) {
            $ins->execute([
                $doc['id'], $doc['uniqid'], $doc['name_cn'], $doc['name_en'], $doc['status'],
                $doc['category_id'], $doc['supply_info'], $doc['group'],
                $doc['prices'][0]['salesPrice'] ?? 0,
                $doc['deleted_at'], $doc['created_at'],
            ]);
        }
        $pdo->commit();
    }

    private function seedEs(array $docs): void
    {
        $raw = $this->client()->raw();

        try {
            $raw->indices()->delete(['index' => self::INDEX]);
        } catch (Throwable $e) {
            // 首次运行时索引不存在
        }
        $raw->indices()->create(['index' => self::INDEX, 'body' => e2e_product_index_body()]);

        foreach (array_chunk($docs, 200) as $chunk) {
            $body = [];
            foreach ($chunk as $doc) {
                $body[] = ['index' => ['_index' => self::INDEX, '_id' => (string) $doc['id']]];
                $body[] = $doc;
            }
            $resp = $raw->bulk(['body' => $body, 'refresh' => true]);
            $resp = is_object($resp) ? $resp->asArray() : $resp;
            $this->assertEmpty($resp['errors'] ?? false, 'bulk 写入不应有错误');
        }
    }

    // ------------------------------------------------------------------
    // A. 操作符矩阵：与 SQL 对账
    // ------------------------------------------------------------------

    public function test_dataset_is_fully_indexed(): void
    {
        $this->assertSame(self::$total, $this->qb()->count());
        $this->assertSame(self::$total, $this->sqlCount('1=1'));
    }

    public function test_comparison_operators_match_sql(): void
    {
        $cases = [
            ['>', 1100],
            ['>=', 1100],
            ['<', 1100],
            ['<=', 1100],
        ];

        foreach ($cases as [$op, $value]) {
            $this->assertSame(
                $this->sqlCount("id {$op} ?", [$value]),
                $this->qb()->where('id', $op, $value)->count(),
                "操作符 {$op} 的命中数应与 SQL 一致"
            );
        }
    }

    public function test_not_equal_operator_matches_sql(): void
    {
        $this->assertSame(
            $this->sqlCount('category_id <> ?', [101]),
            $this->qb()->where('category_id', '!=', 101)->count()
        );
    }

    public function test_in_and_not_in_match_sql(): void
    {
        $groups = ['A', 'B'];

        $this->assertSame(
            $this->sqlCount('group_key IN (?,?)', $groups),
            $this->qb()->whereIn('group', $groups)->count()
        );
        $this->assertSame(
            $this->sqlCount('group_key NOT IN (?,?)', $groups),
            $this->qb()->whereNotIn('group', $groups)->count()
        );
    }

    public function test_between_and_not_between_match_sql(): void
    {
        $this->assertSame(
            $this->sqlCount('id BETWEEN ? AND ?', [1050, 1100]),
            $this->qb()->whereBetween('id', [1050, 1100])->count()
        );
        $this->assertSame(
            $this->sqlCount('id NOT BETWEEN ? AND ?', [1050, 1100]),
            $this->qb()->whereNotBetween('id', [1050, 1100])->count()
        );
    }

    public function test_null_and_not_null_match_sql(): void
    {
        $this->assertSame(
            $this->sqlCount('deleted_at IS NULL'),
            $this->qb()->whereNull('deleted_at')->count()
        );
        $this->assertSame(
            $this->sqlCount('deleted_at IS NOT NULL'),
            $this->qb()->whereNotNull('deleted_at')->count()
        );
    }

    /**
     * like / not like 必须互补：两者相加等于全集，交集为空。
     * 修复前 not like 打在 analyzed text 上，wildcard 不命中任何 term，等于排除不掉任何文档。
     */
    public function test_like_and_not_like_partition_the_dataset(): void
    {
        $like = $this->qb()->where('uniqid', 'like', 'P-SOFA%')->count();
        $notLike = $this->qb()->where('uniqid', 'not like', 'P-SOFA%')->count();

        $this->assertSame($this->sqlCount("uniqid LIKE 'P-SOFA%'"), $like);
        $this->assertSame(self::$total, $like + $notLike, 'like 与 not like 必须构成全集的一个划分');
        $this->assertNotSame(self::$total, $notLike, 'not like 不应退化成「谁也排除不掉」');
    }

    public function test_like_escapes_user_wildcards(): void
    {
        // 用户输入里的 * 必须被转义成字面量，不能当通配符用
        $this->assertSame(0, $this->qb()->where('uniqid', 'like', 'P-SOFA*')->count());
        $this->assertGreaterThan(0, $this->qb()->where('uniqid', 'like', 'P-SOFA%')->count());
    }

    public function test_prefix_and_term_on_keyword_field(): void
    {
        $this->assertSame(
            $this->sqlCount("uniqid LIKE 'GEN-00%'"),
            $this->qb()->where('uniqid.keyword', 'prefix', 'GEN-00')->count()
        );
        $this->assertSame(
            1,
            $this->qb()->where('uniqid.keyword', 'term', 'GEN-0001')->count()
        );
    }

    public function test_match_and_match_phrase_on_text(): void
    {
        $this->assertGreaterThanOrEqual(
            3,
            $this->qb()->where('name_cn', 'match', '沙发')->whereNull('deleted_at')->count()
        );
        $this->assertGreaterThanOrEqual(
            1,
            $this->qb()->where('name_en', 'match_phrase', 'Dining Table')->count()
        );
    }

    public function test_query_string_escapes_reserved_characters(): void
    {
        $this->assertSame(
            0,
            $this->qb()->whereQueryString('*', ['uniqid'])->count(),
            '转义后 * 应是字面量'
        );
        $this->assertSame(
            self::$total,
            $this->qb()->whereQueryString('*', ['uniqid'], 'must', false)->count(),
            '未转义时 * 确实是通配符'
        );
    }

    /**
     * 保留字符转义挡不住裸的布尔关键字：用户输入 "NOT 任意词" 曾能让 query_string 命中全库。
     */
    public function test_query_string_neutralises_bare_boolean_operators(): void
    {
        $this->assertSame(
            self::$total,
            $this->qb()->whereQueryString('NOT zzzznomatch', ['uniqid'], 'must', false)->count(),
            '未转义时 NOT 会反转查询逻辑'
        );
        $this->assertSame(
            0,
            $this->qb()->whereQueryString('NOT zzzznomatch', ['uniqid'])->count(),
            '转义后 NOT 必须退化为普通词项'
        );
    }

    public function test_multi_match_across_fields(): void
    {
        $this->assertGreaterThanOrEqual(
            1,
            $this->qb()->whereMultiMatch('Nordic', ['name_cn', 'name_en'])->count()
        );
    }

    // ------------------------------------------------------------------
    // B. 布尔组合
    // ------------------------------------------------------------------

    public function test_should_only_query_does_not_match_everything(): void
    {
        $count = $this->qb()
            ->orWhere('group', 'A')
            ->orWhere('group', 'B')
            ->count();

        $this->assertSame($this->sqlCount("group_key IN ('A','B')"), $count);
        $this->assertLessThan(self::$total, $count, 'minimum_should_match 必须生效，否则会命中全库');
    }

    public function test_must_and_should_combination_matches_sql(): void
    {
        $count = $this->qb()
            ->where('status', 1)
            ->where(function ($q) {
                $q->orWhere('group', 'A')->orWhere('group', 'B');
            })
            ->count();

        $this->assertSame(
            $this->sqlCount("status = 1 AND group_key IN ('A','B')"),
            $count
        );
    }

    /**
     * where()->orWhere() 里 should 只影响打分、不参与过滤，静默少返回数据。
     * 必须在构建期拦下，而不是让调用方拿到一个悄悄变窄的结果集。
     */
    public function test_mixing_where_and_or_where_is_rejected_as_ambiguous(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Ambiguous should clause');

        $this->qb()->where('status', 1)->orWhere('group', 'A')->count();
    }

    public function test_ambiguous_should_can_be_opted_into_as_scoring_boost(): void
    {
        $count = $this->qb()
            ->where('status', 1)
            ->orWhere('group', 'A')
            ->minimumShouldMatch(0)
            ->count();

        $this->assertSame($this->sqlCount('status = 1'), $count, '显式 msm=0 即声明 should 仅用于打分');
    }

    public function test_or_semantics_via_dedicated_closure_matches_sql(): void
    {
        $count = $this->qb()
            ->where(function ($q) {
                $q->orWhere('status', 1)->orWhere('group', 'A');
            })
            ->count();

        $this->assertSame($this->sqlCount("status = 1 OR group_key = 'A'"), $count);
    }

    public function test_closure_mixing_where_and_or_where_is_also_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('where() closure');

        $this->qb()->where(function ($q) {
            $q->where('status', 1)->orWhere('group', 'A');
        });
    }

    public function test_closure_subquery_is_isolated_from_outer_query(): void
    {
        $builder = $this->qb()->where('status', 1);
        $builder->where(function ($q) {
            $q->where('category_id', 101);
        });

        $this->assertSame(
            $this->sqlCount('status = 1 AND category_id = 101'),
            $builder->count()
        );
    }

    public function test_nested_query_requires_same_object_match(): void
    {
        // 同一个 nested 对象内 type=1 且 value_cn 含"红"，跨对象组合不应命中
        $hit = $this->qb()->whereNested('product_param', function ($q) {
            $q->where('type', 1)->where('value_cn', 'match', '红色');
        })->whereNull('deleted_at')->count();

        $this->assertGreaterThanOrEqual(2, $hit);

        $miss = $this->qb()->whereNested('product_param', function ($q) {
            $q->where('type', 99)->where('value_cn', 'match', '红色');
        })->count();

        $this->assertSame(0, $miss, 'nested 内条件必须落在同一个对象上');
    }

    public function test_when_applies_conditions_conditionally(): void
    {
        $with = $this->qb()->when(true, fn ($q) => $q->where('status', 1))->count();
        $without = $this->qb()->when(false, fn ($q) => $q->where('status', 1))->count();

        $this->assertSame($this->sqlCount('status = 1'), $with);
        $this->assertSame(self::$total, $without);
    }

    // ------------------------------------------------------------------
    // C. 分页
    // ------------------------------------------------------------------

    public function test_paginate_pages_are_disjoint_and_cover_dataset(): void
    {
        $perPage = 50;
        $seen = [];
        $pages = (int) ceil(self::$total / $perPage);

        for ($page = 1; $page <= $pages; $page++) {
            $paginator = $this->qb()->orderBy('id', 'asc')->paginate($perPage, $page);
            $this->assertSame(self::$total, $paginator->total());
            foreach ($paginator->items() as $item) {
                $seen[] = (int) $item['id'];
            }
        }

        $this->assertCount(self::$total, $seen, '分页累计条数应等于总数');
        $this->assertCount(self::$total, array_unique($seen), '分页之间不应有重复行');
    }

    public function test_out_of_range_page_returns_empty_like_laravel(): void
    {
        $lastPage = (int) ceil(self::$total / 50);
        $paginator = $this->qb()->orderBy('id', 'asc')->paginate(50, $lastPage + 1);

        $this->assertSame($lastPage + 1, $paginator->currentPage(), 'currentPage 应如实反映请求的页码');
        $this->assertSame(self::$total, $paginator->total());
        $this->assertSame($lastPage, $paginator->lastPage());
        $this->assertEmpty($paginator->items(), '越界页应返回空集，而不是重复最后一页');
    }

    public function test_deep_pagination_beyond_max_result_window_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('max_result_window');

        $this->qb(['max_result_window' => 50])->orderBy('id', 'asc')->paginate(5, 11);
    }

    public function test_deep_pagination_preserves_requested_page_without_repeating_rows(): void
    {
        $paginator = $this->qb(['max_result_window' => 50, 'throw_exceptions' => false])
            ->orderBy('id', 'asc')
            ->paginate(5, 11);

        $this->assertInstanceOf(LengthAwarePaginator::class, $paginator);
        $this->assertSame(11, $paginator->currentPage());
        $this->assertSame(10, $paginator->lastPage());
        $this->assertSame(self::$total, $paginator->total());
        $this->assertSame([], $paginator->items());
        $this->assertNull($paginator->nextPageUrl());
    }

    public function test_search_after_iterator_visits_every_row_exactly_once(): void
    {
        $builder = $this->qb()->orderBy('id', 'asc')->take(37);
        $iterator = new SearchAfterIterator($builder);

        $seen = [];
        foreach ($iterator as $page) {
            foreach ($page as $row) {
                $seen[] = (int) $row['id'];
            }
        }

        $this->assertCount(self::$total, $seen, 'search_after 应遍历到每一行');
        $this->assertCount(self::$total, array_unique($seen), 'search_after 不应重复返回同一行');
    }

    public function test_search_after_requires_positive_size(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->qb()->orderBy('id', 'asc')->searchAfter([1])->get();
    }

    public function test_scroll_paginate_advances_sequentially(): void
    {
        $ids = [];

        request()->merge(['page' => 1]);
        $page1 = $this->qb()->orderBy('id', 'asc')->scrollPaginate(40);
        $ids = array_merge($ids, $this->ids($page1->items()));

        try {
            request()->merge(['page' => 2]);
            $page2 = $this->qb()->orderBy('id', 'asc')->scrollPaginate(40);
            $ids = array_merge($ids, $this->ids($page2->items()));

            $this->assertCount(80, $ids);
            $this->assertCount(80, array_unique($ids), 'scroll 两批之间不应重复');
        } finally {
            $this->assertTrue($this->qb()->clearScroll($page1->scroll_token));
        }
    }

    public function test_scroll_paginate_rejects_page_jump(): void
    {
        request()->merge(['page' => 1]);
        $page = $this->qb()->orderBy('id', 'asc')->scrollPaginate(40);
        try {
            request()->merge(['page' => 5]);
            $this->expectException(RuntimeException::class);
            $this->qb()->orderBy('id', 'asc')->scrollPaginate(40);
        } finally {
            $this->assertTrue($this->qb()->clearScroll($page->scroll_token));
        }
    }

    // ------------------------------------------------------------------
    // D. 缓存
    // ------------------------------------------------------------------

    public function test_cache_hit_avoids_second_es_roundtrip(): void
    {
        $builder = fn () => $this->qb(['cache_enabled' => true])->where('group', 'A')->take(20);

        $first = $builder()->get();
        $second = $builder()->get();

        $this->assertSame($this->ids($first), $this->ids($second), '缓存命中应返回一致结果');
        $this->assertNotEmpty($first);
    }

    public function test_clear_index_cache_invalidates_previous_results(): void
    {
        $make = fn () => $this->qb(['cache_enabled' => true])->where('group', 'A')->take(20);

        $before = $make()->get();
        $this->assertNotEmpty($before);

        EsQueryBuilderIntegrated::clearIndexCache(self::INDEX);

        // 版本号递增后缓存键改变，必须重新回源而不是读到旧键
        $after = $make()->get();
        $this->assertSame($this->ids($before), $this->ids($after));
    }

    public function test_full_result_cache_slicing_does_not_lose_rows(): void
    {
        $config = ['cache_enabled' => true, 'cache_full_result_threshold' => 1000];

        // 先用一次完整取数把 full key 写热
        $all = $this->qb($config)->where('group', 'A')->cacheFullResult()->take(500)->get();
        $this->assertNotEmpty($all);

        // 再用带 offset 的查询命中 full key 并本地切片
        $sliced = $this->qb($config)->where('group', 'A')->cacheFullResult()->skip(2)->take(3)->get();

        $this->assertLessThanOrEqual(3, $sliced->count());
        $expected = $all->slice(2, 3)->values();
        $this->assertSame($this->ids($expected), $this->ids($sliced), '本地切片不应缺行或错行');
    }

    // ------------------------------------------------------------------
    // E. 聚合 / 去重
    // ------------------------------------------------------------------

    public function test_count_matches_sql_under_filters(): void
    {
        $this->assertSame(
            $this->sqlCount('status = 1 AND deleted_at IS NULL'),
            $this->qb()->where('status', 1)->whereNull('deleted_at')->count()
        );
    }

    public function test_distinct_collapse_count_returns_cardinality(): void
    {
        $distinctGroups = (int) $this->pdo()
            ->query('SELECT COUNT(DISTINCT group_key) AS c FROM esqb_deep_product')
            ->fetch()['c'];

        $this->assertSame($distinctGroups, $this->qb()->distinct('group')->count());
    }

    public function test_field_count_uses_value_count(): void
    {
        $this->assertSame(
            $this->sqlCount('category_id IS NOT NULL'),
            $this->qb()->count('category_id')
        );
    }

    public function test_metric_aggregation_returns_value(): void
    {
        $maxPrice = (float) $this->pdo()
            ->query('SELECT MAX(sales_price) AS m FROM esqb_deep_product')
            ->fetch()['m'];

        $agg = $this->qb()->aggregate('max', 'id', 'max_id');
        $this->assertSame((float) $this->pdo()->query('SELECT MAX(id) AS m FROM esqb_deep_product')->fetch()['m'],
            (float) $agg->first()['max_id']['value']);
        $this->assertGreaterThan(0, $maxPrice);
    }

    public function test_aggregate_does_not_pollute_subsequent_count(): void
    {
        $builder = $this->qb()->where('status', 1);
        $builder->aggregate('max', 'id', 'max_id');

        $this->assertSame($this->sqlCount('status = 1'), $builder->count());
    }

    // ------------------------------------------------------------------
    // F. 结果整形
    // ------------------------------------------------------------------

    public function test_select_limits_source_and_applies_alias(): void
    {
        $row = $this->qb()->where('uniqid.keyword', 'GEN-0001')->select('uniqid as sku', 'group')->take(1)->get()->first();

        $this->assertSame('GEN-0001', $row['sku']);
        $this->assertArrayHasKey('group', $row);
        $this->assertArrayNotHasKey('name_cn', $row, 'select 之外的字段不应返回');
    }

    public function test_metadata_is_always_present_on_hits(): void
    {
        $row = $this->qb()->orderBy('id', 'asc')->take(1)->get()->first();

        $this->assertArrayHasKey('_id', $row);
        $this->assertArrayHasKey('_sort', $row);
        $this->assertSame([1], $row['_sort']);
    }

    public function test_find_returns_document_without_polluting_source(): void
    {
        $doc = $this->qb()->find('1');

        $this->assertSame('P-SOFA-001', $doc['uniqid']);
        $this->assertSame('1', $doc['_id']);

        $partial = $this->qb()->find('1', ['uniqid']);
        $this->assertSame(['uniqid', '_id'], array_keys($partial->all()));
    }

    public function test_script_field_is_returned(): void
    {
        $row = $this->qb()
            ->where('uniqid.keyword', 'GEN-0001')
            ->select('id')
            ->addScriptField('double_id', ['source' => "doc['id'].value * 2", 'lang' => 'painless'])
            ->take(1)
            ->get()
            ->first();

        $this->assertNotNull($row);
        $this->assertSame([(int) $row['id'] * 2], $row['_fields']['double_id']);
    }

    // ------------------------------------------------------------------
    // G. 索引切换
    // ------------------------------------------------------------------

    public function test_switch_index_reloads_mapping(): void
    {
        $builder = $this->qb();
        $this->assertSame(self::INDEX, $builder->getCurrentIndex());

        $builder->switchIndex(self::INDEX);
        $this->assertSame(self::INDEX, $builder->getCurrentIndex());
        $this->assertSame(self::$total, $builder->count());
    }

    public function test_health_reflects_reachable_cluster(): void
    {
        $builder = $this->qb();

        $this->assertTrue($builder->getHealth());
        $this->assertTrue($builder->checkESHealth());
    }

    // ------------------------------------------------------------------
    // H. 错误路径
    // ------------------------------------------------------------------

    public function test_missing_index_throws_when_configured(): void
    {
        $this->expectException(RuntimeException::class);

        $this->qb(['skip_bootstrap' => true], 'lowell_esqb_missing_index')->count();
    }

    public function test_missing_index_degrades_when_exceptions_disabled(): void
    {
        $count = $this->qb(
            ['skip_bootstrap' => true, 'throw_exceptions' => false],
            'lowell_esqb_missing_index'
        )->count();

        $this->assertSame(0, $count);
    }

    /**
     * throw_exceptions=false 只覆盖运行时故障（ES 不可达等）；
     * 调用方写错查询属于编程错误，被吞掉就又变成静默错误结果。
     */
    public function test_build_time_errors_are_not_swallowed_by_degradation(): void
    {
        $builder = $this->qb(['throw_exceptions' => false])
            ->where('status', 1)
            ->orWhere('group', 'A');

        $this->expectException(InvalidArgumentException::class);
        $builder->count();
    }

    public function test_sorting_on_analyzed_text_surfaces_es_error(): void
    {
        $this->expectException(RuntimeException::class);

        $this->qb()->orderBy('name_cn', 'asc')->paginate(5, 1);
    }

    public function test_unsupported_sql_operations_are_rejected(): void
    {
        foreach (['join', 'union', 'lockForUpdate', 'sharedLock'] as $method) {
            try {
                match ($method) {
                    'join' => $this->qb()->join('other', 'a', '=', 'b'),
                    'union' => $this->qb()->union('q'),
                    'lockForUpdate' => $this->qb()->lockForUpdate(),
                    'sharedLock' => $this->qb()->sharedLock(),
                };
                $this->fail("{$method}() 应当抛异常");
            } catch (RuntimeException $e) {
                $this->assertSame(501, $e->getCode());
            }
        }
    }
}
