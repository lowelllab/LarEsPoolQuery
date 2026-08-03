# lowell/laravel-es-query-builder

Laravel 风格 Elasticsearch 查询构建器：链式 DSL、分页（from/size / search_after / scroll）、缓存、nested；通过适配层同时支持 elasticsearch-php **7.x** 与 **8.x**。

## 安装

```bash
composer require lowell/laravel-es-query-builder
composer require elasticsearch/elasticsearch:^8.15
# ES 7 集群：composer require elasticsearch/elasticsearch:^7.17
php artisan vendor:publish --tag=es-query-builder-config
```

## 快速使用

```php
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;

$client = EsClientFactory::fromConfig(config('elasticsearch.client'));
$products = (new EsQueryBuilderIntegrated($client, 'products'))
    ->where('status', 1)
    // 两参数等价于三参数的 '='；对 text 字段按 mapping 走 match，需要整词请用 name_cn.keyword
    ->where('name_cn', '沙发')
    ->orderBy('updated_at', 'desc')
    ->paginate(20);
```

需要 OR 语义时不要写成 `->where(...)->orWhere(...)`——那样 `orWhere` 不参与过滤，
构建期会直接抛异常。正确写法见[下方章节](#or-查询的正确写法)。

## 重要行为

| 配置 / 行为 | 说明 |
|-------------|------|
| `force_minimum_should_match`（默认 true） | **仅** should（无 must/filter/must_not）且 msm 缺失/0 时强制为 1 |
| should 语义歧义拦截 | must/filter 与 should 共存且未显式设 msm 时抛 `InvalidArgumentException`。ES 在这种组合下把 msm 默认成 0，should 只影响打分、不参与过滤——`where()->orWhere()` 会静默少返回数据。见下方「OR 查询的正确写法」 |
| `expected_version` | 可选；非空时版本不一致才 warning |
| `skip_bootstrap` | 跳过 info+mapping（测试/子查询） |
| `elasticsearch.prefix` | 容器解析 `default_index` 时自动前置；名字已带前缀则不重复拼接 |
| `cache_ttl` | default 策略的基准：复杂查询 = 基准，简单查询 = 6 倍；`cache_strategy=custom` 时直接使用 |
| `like_prefers_keyword_subfield`（默认 true） | `like`/`not like`/`wildcard` 落在 text 上时改打 `.keyword` 子字段；无子字段或置 false 时保持原字段。两者始终打同一字段，`not like` 与 `like` 互补 |
| 非法值拦截 | 除 `in`/`not in`/`between`/`not between`（及 date 的 `=` 两元组）外，操作符收到列表值（`['a','b']`）直接抛 `InvalidArgumentException`；选项数组请用关联形态 `['query'=>..., 'operator'=>...]` |
| 非法条件拦截 | 不支持的操作符、`between` 参数个数不对、`dis_max` 传标量、bool 子句名拼错，一律抛 `InvalidArgumentException`，不再静默丢弃条件（丢条件会让过滤失效） |
| `query_string` 转义 | 除保留字符外，还会把大写 `AND`/`OR`/`NOT`/`TO` 降为小写。Lucene 只认大写形态，否则用户输入 `NOT 任意词` 可命中全库 |
| DSL 调试日志 | 宿主未配置 `esdsl` 通道时回退默认通道，日志失败不影响查询 |
| 子查询 | 闭包自动 `newSubBuilder()`，不重复打 ES |
| 缓存击穿 | 重试耗尽后回源查询，不返回空集合 |
| `search_after` | 必须 `take()/size > 0`；游标读 `_sort`（`_source` 同名字段不会遮蔽） |
| 缓存失效 | `EsQueryBuilderIntegrated::clearIndexCache($index)` 递增索引缓存版本，任意 Cache 驱动可用 |
| 深分页 | 超过 `max_result_window` 会抛异常（`throw_exceptions=false` 时降级并告警），不会静默回到第 1 页 |
| 越界页码 | 与 Laravel `paginate()` 一致：返回空集，`currentPage()` 如实反映请求页码，不钳制到最后一页 |
| `throw_exceptions` 的边界 | 只覆盖运行时故障（ES 不可达、查询被拒等）。调用方写错查询抛出的 `InvalidArgumentException` 一律原样上抛，不降级、不包装 |
| `scrollPaginate` | 仅支持顺序翻页；默认 session 存储下跳页抛异常 |
| 布尔配置 | `log_queries` / `throw_exceptions` / `cache_enabled` / `skip_bootstrap` / `force_minimum_should_match` / `like_prefers_keyword_subfield` 统一按布尔归一，`.env` 写 `false` 生效 |

## OR 查询的正确写法

ES 的 `bool` 与 SQL 的 `OR` 不是一回事：一旦 `bool` 里同时有 `must`/`filter` 和 `should`，
`minimum_should_match` 默认为 **0**，`should` 就退化成纯打分项，完全不参与过滤。
所以下面这种从 Laravel 直译过来的写法拿不到 OR 语义（实测 `status=1 OR group='A'` 会退化成只剩 `status=1`），
本包会在构建期直接抛 `InvalidArgumentException` 拦下：

```php
// 错误：orWhere 不参与过滤，结果静默变窄
$qb->where('status', 1)->orWhere('group', 'A');

// 错误：闭包里混写 where 和 orWhere，同样的陷阱
$qb->where(fn ($q) => $q->where('status', 1)->orWhere('group', 'A'));
```

把 OR 分支放进只含 `orWhere` 的独立闭包：

```php
// 正确：status = 1 OR group = 'A'
$qb->where(function ($q) {
    $q->orWhere('status', 1)->orWhere('group', 'A');
});

// 正确：status = 1 AND (group = 'A' OR group = 'B')
$qb->where('status', 1)->where(function ($q) {
    $q->orWhere('group', 'A')->orWhere('group', 'B');
});
```

确实想用 `should` 做打分加权（命中的排前面，不命中的照样返回）时，显式表态即可：

```php
$qb->where('status', 1)->orWhere('name_cn', 'match', '沙发')->minimumShouldMatch(0);
```

## 使用边界（摘要）

- **是** Laravel 风格 ES 查询构建器；**不是** SQL ORM / 同步管道 / 分析器运维工具。
- 不支持 `join` / `union` / `lock`；数据写入与 mapping 由宿主负责。
- nested 参数名+值须同一 `whereNested`；已是 keyword 的字段不要再拼 `.keyword`。
- 完整边界说明见 [`examples/README.md#使用边界说明`](examples/README.md#使用边界说明)，硬约束见 [`spec/global/constraints.md`](spec/global/constraints.md)。

## 集群节点故障切换

```env
ES_HOSTS=http://es1:9200,http://es2:9200,http://es3:9200
# 留空则 retries = 节点数（跨节点重试）
# ES_RETRIES=3
ES_NODE_RESURRECT=true
# ES 8.x：每隔 N 秒通过 /_nodes/http 刷新节点列表；0=关闭（默认，建议保持）
ES_SNIFF_INTERVAL=0
# ES 7.x：原生 sniff on start
ES_SNIFF_ON_START=false
```

行为说明：
- 请求失败时官方 Transport 将节点标 dead，并在 `retries` 内切换下一节点
- `ES_NODE_RESURRECT=true` 时对 dead 节点 `HEAD /` 探活（支持 Basic Auth），恢复后重新加入轮询
- `ES_SNIFF_INTERVAL>0`（8.x）会软嗅探集群 HTTP 发布地址并合并进节点池

**软嗅探的适用条件**：`/_nodes/http` 返回的是集群自己看到的 `publish_address`。ES 跑在 Docker、
k8s 或 NAT 之后时，该地址（如 `172.20.0.2:9200`）对应用侧通常不可路由。本包会在合并前对每个嗅探
到的地址做一次带超时的 `HEAD /` 探测，不可达的直接丢弃，因此不会再把请求打进黑洞；但探测本身有成本，
**只有在应用与 ES 处于同一可路由网段、且集群节点会动态增减时才建议开启**。固定节点列表直接写
`ES_HOSTS` 即可，保持 `ES_SNIFF_INTERVAL=0`。

## 测试

```bash
cp .env.testing.example .env.testing   # 填写 ES_PASSWORD / DB_*
composer install
composer test:unit
composer test:integration              # Docker ES @9200
composer test:e2e                      # MySQL(13306) 灌数 → ES → 查询构建器全链路
```

密钥只放 `.env.testing`（已 gitignore）。  
E2E 会在 `estest` 库创建 `esqb_product*` 表并写入 12 条商品，同步到索引 `lowell_esqb_e2e_product`。

## 目录

| 路径 | 说明 |
|------|------|
| `src/` | 包源码 |
| `config/` | Laravel 配置 |
| `examples/` | 完整实例：SQL→索引→同步→查询，见 [`examples/README.md`](examples/README.md) |
| `tests/` | Unit + Integration |
| `spec/global/` | 扩展全局约束（后续任务必读） |

## 约束

硬约束见 [`spec/global/constraints.md`](spec/global/constraints.md)。
