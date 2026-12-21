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

### 无 Laravel 请求时使用游标分页

```php
use Lowell\EsQueryBuilder\Pagination\PaginationContext;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

// 两次调用使用相同的筛选和唯一排序键。按业务需要只保留可公开的链接参数。
$readPage = static function (array $params) use ($client) {
    $context = new PaginationContext('/products', array_intersect_key($params, [
        'page' => true, 'last_sort' => true,
    ]));
    return (new QueryBuilder($client, 'products', ['pagination_context' => $context]))
        ->where('status', 1)->orderBy('id', 'asc')->cursorPaginate(20);
};

$first = $readPage([]);
if (($url = $first->nextPageUrl()) !== null) {
    parse_str(parse_url($url, PHP_URL_QUERY), $next);
    $second = $readPage($next);
}
```

`$client` 的独立创建方式和缓存注入见[仅安装 Illuminate 组件](../README.md#仅安装-illuminate-组件)。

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
$sorted = $qb->newQuery()->whereNull('deleted_at', 'filter')->orderBy('id');
$page1 = $sorted->paginate(4, 1);
$page2 = $sorted->paginate(4, 2);

// 手动续页要使用相同的排序与筛选，避免在原构建器上重复添加 orderBy。
$page2sa = (clone $sorted)->searchAfter($page1->last_sort)->take(4)->get();

// 在独立的 HTTP 列表路由中，每次用相同查询处理 nextPageUrl() 携带的参数。
$cursor = $sorted->cursorPaginate(4);
$next = $cursor->nextPageUrl();

// 后台导出期间允许并发更新时使用快照。
foreach ($sorted->pitIterator(500) as $row) {
    // 处理一条记录
}

$sorted->withCache()->cacheStrategy('custom')->cacheTTL(600)->setVersion('2.1')->get();
$sorted->count();
$qb->newQuery()->distinct('parent_uniqid')->paginate(20);
```

`paginate()` 的请求窗口受 `max_result_window` 限制，窗口内超过实际末页返回空集合。游标分页使用唯一且可排序的业务字段作为最后一项，重复的边界值会触发异常。分页探针可在执行 `composer test:e2e` 后运行 `php scripts/probe-pagination.php`。

多进程共享缓存建议使用 Redis。需要写后立即可搜时，单条和批量写入可设置 `ES_WRITE_REFRESH=wait_for`。关闭自动刷新时请使用 `refresh=true` 或在整批写完后调用 `IndexManager::refresh()`。详见[深分页与并发读取](../README.md#深分页与并发读取)和[缓存与接入](../README.md#缓存与接入)。

---

## 6. 调试

```php
$dsl = $qb->toSql();
$compact = $qb->toDslJson();
$before = $qb->toDslJson(optimized: false);
$stats = $qb->queryStats();
```

`toDslJson()` 含实际查询值，只在受控环境中查看。`ES_LOG_QUERIES=true` 输出排序、聚合、游标等结构标记和缓存状态，不记录完整请求。

## 7. 观察超时与重试

以下示例将单次请求限制为 3 秒，包含重试的总预算为 5 秒，耗时达到 500 毫秒时记为慢请求。

```env
ES_CONNECT_TIMEOUT=0.5
ES_REQUEST_TIMEOUT=3
ES_TOTAL_TIMEOUT=5
ES_PROBE_TIMEOUT=0.3
ES_RETRIES=1
ES_OBSERVABILITY_ENABLED=true
ES_SLOW_REQUEST_MS=500
```

Laravel 默认日志中，`type=request`、`operation=search`、`outcome=success`、`retries=1`、`retry_reason=timeout` 表示首次搜索超时，重试后成功。`duration_ms` 统计整个调用，`took_ms` 来自最后一次 ES 响应。若 `type=cache` 且 `outcome=wait`，查看 `wait_ms` 了解等待其他进程填充缓存的时间。

写入超时后应先核对 ES 中的实际状态。参见[请求超时与可观测性](../README.md#请求超时与可观测性)。
