# 查询构建器速查

完整链路（SQL → 索引 → 同步 → 查询）见 [`README.md`](README.md)。  
配方代码：[`QueryRecipes.php`](QueryRecipes.php)。  
**使用边界（必读）：** [`README.md`「使用边界说明」](README.md#使用边界说明)。

### 边界速记

- [高级查询与版本能力](../README.md#高级查询与版本能力)覆盖 PIT、SQL、ES|QL、精确向量检索、kNN 和语义查询。`pitIterator()` 自动续用最新快照标识，不与已有的 `searchAfter()` 混用。
- 本包支持查询和[文档、索引管理](../README.md#文档与索引管理)。SQL 同步由宿主处理，查询不支持 join/union。
- `filter`+`should` 必须手写 `minimumShouldMatch(1)`。
- nested 名值同层；keyword 字段勿乱加 `.keyword`；全文用 `match` 勿对 text 中间 like。
- examples 不 autoload；mapping/样例数据以线上与 `composer test:e2e` 为准。

---

## 1. 接入

本页沿用 `EsQueryBuilderIntegrated`，与 `QueryRecipes.php` 的参数类型一致。新项目也可以使用 `Lowell\EsQueryBuilder\Query\QueryBuilder`，两个入口的查询方法相同。

```php
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;

$client = EsClientFactory::fromConfig(config('elasticsearch.client'));
// 或 app(EsClientInterface::class)

$index = config('elasticsearch.prefix') . 'product'; // 联调可用 lowell_esqb_e2e_product
$qb = new EsQueryBuilderIntegrated($client, $index, config('elasticsearch.query_builder', []));

$products = $qb
    ->where('status', 1)
    ->where('name_cn', 'match', '沙发')
    ->orderBy('id', 'desc')
    ->paginate(20);

echo $qb->toSql(); // 调试 DSL
```

---

## 2. Bool 语义

| 子句 | 含义 |
|------|------|
| `must` | 必须满足（计分） |
| `should` | 满足加分；**仅 should** 时默认 `minimum_should_match=1` |
| `filter` | 过滤，不计分（状态、部门等） |
| `must_not` | 必须不满足 |

`must`/`filter` 与 `should` 共存且没写 `minimum_should_match` 时，ES 把它默认成 0，
`should` 就只影响打分、完全不参与过滤。这会让 `->where(...)->orWhere(...)` 静默少返回数据，
因此构建期会直接抛 `InvalidArgumentException`。两种表态方式：

```php
// 要 OR 语义：把 orWhere 放进只含 orWhere 的独立闭包
$qb->where('status', 1)->where(function ($q) {
    $q->orWhere('group', 'A')->orWhere('group', 'B');
});

// 要 should 只做打分加权：显式声明
$qb->where('status', 1)->orWhere('name_cn', 'match', '沙发')->minimumShouldMatch(0);
```

配合 `filter` 使用扁平 `should` 时，同样需要显式 `->minimumShouldMatch(1)`（见 `QueryRecipes::nestedOrQuery`）。

---

## 3. 常用条件

```php
$qb->where('category_id', 1)
   ->where('id', '>', 0)
   ->whereIn('id', [1, 2, 3])
   ->whereBetween('id', [1, 12])
   ->whereNull('deleted_at', 'filter')
   ->where('name_cn', 'match', ['query' => '红色沙发', 'operator' => 'and'])
   ->whereMatchPhraseWithSlop('name_cn', '红色沙发', ['slop' => 1, 'boost' => 10])
   ->whereNested('product_param', function ($q) {
       $q->where('name_cn.keyword', '颜色')->where('value_cn.keyword', '红色');
   })
   ->when($keyword, fn ($q) => $q->where('name_cn', 'match', $keyword));
```

`like` → `wildcard`（会转义用户 `*`/`?`）；只对 **keyword** 做前缀，勿对 `text` 写 `%词%`。

---

## 4. 实例配方（摘要）

商品属性多选可以写成下面的形式。颜色允许任选，材质必须同时满足。每组值不能为空。

```php
$qb->whereAttributes(['颜色' => ['蓝色', '红色'], '材质' => ['实木']]);
$stats = $qb->queryStats(); // nested_count 为 2
$rows = $qb->get();
```

自定义字段请参考 [whereNestedIn 与复杂度配置](../README.md#嵌套属性多选)。

### 4.1 多条件嵌套 OR — `QueryRecipes::nestedOrQuery`

`name_cn` 蓝色|桌 **OR** nested 橡木 **OR** nested(长度=120)。扁平 `should` + `msm=1`。

### 4.2 逐层精确 filter — `QueryRecipes::layeredExactFilter`

全部 `filter`：软删 → 上架 → 部门/分组 → 两层 nested 参数对 → 类目。E2E 命中 `P-CHAIR-001`。

### 4.3 多条件模糊 — `fuzzyMultiOr` / `fuzzyMultiAnd`

硬条件 `filter`；模糊用 `match` 挂 `should`（OR）或 `must`（AND）。

完整 PHP + DSL JSON 与探针命令见 [`README.md` §4](README.md)。

---

## 5. 排序 / 分页 / 缓存 / 聚合

```php
// from/size：浅分页；返回 LengthAwarePaginator，含 total / last_sort
$page1 = $qb->whereNull('deleted_at', 'filter')->orderBy('id', 'asc')->paginate(4, 1);
$page2 = $qb->whereNull('deleted_at', 'filter')->orderBy('id', 'asc')->paginate(4, 2);

// search_after：深分页；必须 orderBy + take/size>0，cursor 用上一页 last_sort
$page2sa = $qb->orderBy('id', 'asc')->searchAfter($page1->last_sort)->take(4)->get();

$qb->withCache(true)->cacheTTL(600)->setVersion('2.1')->get();

$qb->count();
$qb->distinct('parent_uniqid')->paginate(20); // collapse；count 走 cardinality
```

边界：`from/size` 受 `max_result_window`（默认 10000）；越界页码会被钳到最后一页；`search_after` 无 `take` 会抛错。  
本地探针：`php scripts/probe-pagination.php`（需已 `composer test:e2e`）。

宿主建议 `CACHE_DRIVER=redis`；包只依赖 `illuminate/cache`。

---

## 6. 调试

```php
$dsl = $qb->toSql();
$compact = $qb->toDslJson();
$before = $qb->toDslJson(optimized: false);
$stats = $qb->queryStats();
```

开启 `elasticsearch.query_builder.log_queries` 后输出完整请求参数。
