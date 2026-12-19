# lowell/laravel-es-query-builder

Laravel 风格的 Elasticsearch 查询构建器，支持链式 DSL、分页（from/size、search_after、scroll）、缓存和 nested 查询。ES **7.17、8.x、9.x** 共用查询、[文档写入、批量操作、索引和别名管理](#文档与索引管理) API。

## 安装

```bash
# 按集群版本选择一条安装命令，示例分别对应 ES 9.6、8.19、7.17
composer require lowell/laravel-es-query-builder "elasticsearch/elasticsearch:9.6.*"
# composer require lowell/laravel-es-query-builder "elasticsearch/elasticsearch:8.19.*"
# composer require lowell/laravel-es-query-builder "elasticsearch/elasticsearch:7.17.*"
php artisan vendor:publish --tag=es-query-builder-config
```

要求 PHP ^8.2、Illuminate 11 或 12。官方客户端和 Guzzle 均为运行依赖。**已有应用升级前请在宿主的 `composer.json` 中明确约束客户端版本**，否则 Composer 可能选择比当前集群更新的主版本。建议与服务端主、次版本对齐，部署时使用宿主的 `composer.lock`。

| 服务端 | 官方客户端 | 适配器 | 节点管理 |
|---|---|---|---|
| 7.17.x | 7.17.x | `Elasticsearch7Adapter` | 原生连接池，可开启启动嗅探 |
| 8.x | 8.x | `Elasticsearch8Adapter` | 轮询、探活、可选定期嗅探 |
| 9.x | 9.x | `Elasticsearch9Adapter` | 与 8.x 共用响应处理和节点管理 |

`EsClientFactory::fromConfig()` 和 `wrap()` 根据实际加载的官方 `Client::VERSION` 选择适配器，遇到未知版本会报错。一个 Composer 安装只选择一个官方客户端版本。`wrap()` 也接受自定义 `EsClientInterface` 实例并原样返回。

构建器默认读取一次集群信息。若服务端和客户端主版本不同，会记录警告以便排查滚动升级。此检查不额外发请求，也不会自动更换客户端。若服务端拒绝该版本的请求，可能在返回版本信息前就报错。正式部署按上表配对。

## 快速使用

新代码可使用 `Lowell\EsQueryBuilder\Query\QueryBuilder`。已有应用继续使用 `EsQueryBuilderIntegrated` 即可。两个入口共用查询实现、字段映射缓存和结果缓存。Laravel 容器每次解析都会创建独立的构建器。

```php
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

$client = EsClientFactory::fromConfig(config('elasticsearch.client'));
$products = (new QueryBuilder($client, 'products'))
    ->where('status', 1)
    // 两参数等价于三参数的 '='；对 text 字段按 mapping 走 match，需要整词请用 name_cn.keyword
    ->where('name_cn', '沙发')
    ->orderBy('updated_at', 'desc')
    ->paginate(20);
```

使用默认索引时可以直接调用 `app(QueryBuilder::class)`。手动切换到新入口时，如果闭包、参数或返回值显式声明了旧类，也要将类型改为 `QueryBuilder`。旧入口的 `newQuery()` 和闭包仍会收到 `EsQueryBuilderIntegrated` 实例。两种入口都能传给 `SearchAfterIterator`。

需要 OR 语义时不要写成 `->where(...)->orWhere(...)`——那样 `orWhere` 不参与过滤，
构建期会直接抛异常。正确写法见[下方章节](#or-查询的正确写法)。

## 重要行为

| 配置 / 行为 | 说明 |
|-------------|------|
| `force_minimum_should_match`（默认 true） | **仅** should（无 must/filter/must_not）且 msm 缺失/0 时强制为 1 |
| should 语义歧义拦截 | must/filter 与 should 共存且未显式设 msm 时抛 `InvalidArgumentException`。ES 在这种组合下把 msm 默认成 0，should 只影响打分、不参与过滤——`where()->orWhere()` 会静默少返回数据。见下方「OR 查询的正确写法」 |
| `expected_version` | 可选，额外检查服务端的完整版本号，和期望值不符时告警 |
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
| 缓存失效 | `QueryBuilder::clearIndexCache($index)` 同时失效普通查询、完整结果与分页缓存。复用已有实例也生效 |
| 分页缓存 | 仅缓存记录和总数，页面链接使用当前请求的参数。字段别名不同的查询各自缓存 |
| 深分页 | 普通分页超出 `max_result_window` 时抛异常或按配置告警降级。使用 `searchAfter()` 时请指定稳定排序和正数页大小，游标分页不发送 `from` |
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

## 文档与索引管理

四个管理器都要求传入实际索引名或别名。它们不读取默认索引，也不自动拼接 `elasticsearch.prefix`。示例使用独立的演示索引，执行前请确认名称未被占用。

```php
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;

$indices = app(IndexManager::class);
$aliases = app(AliasManager::class);
$docs = app(DocumentManager::class);
$bulk = app(BulkManager::class);

$index = 'demo_products_v1';
$alias = 'demo_products';
$indices->create($index, [
    'mappings' => ['properties' => [
        'sku' => ['type' => 'keyword'],
        'stock' => ['type' => 'integer'],
    ]],
]);
$aliases->add($alias, $index, ['is_write_index' => true]);

$created = $docs->create($alias, 1, ['sku' => 'A', 'stock' => 10]);
$docs->update($alias, 1, ['stock' => 9], [
    'if_seq_no' => $created['_seq_no'],
    'if_primary_term' => $created['_primary_term'],
    'refresh' => 'wait_for',
]);
$source = $docs->get($alias, 1)['_source'];
$docs->upsert($alias, 2, ['sku' => 'B', 'stock' => 3]);
$docs->delete($alias, 2);
```

`create` 只新增，重复 ID 抛出 409。`index($index, $id, $document)` 会完整替换同 ID 的文档，传入 `null` 由 ES 生成 ID。`update` 合并字段，`upsert` 在文档缺失时创建。`exists` 返回布尔值。SDK 的 404、409 等异常会向调用方传递，写入不会使用查询端的降级策略。

### 批量与按条件操作

```php
$result = $bulk->execute($alias, [
    ['action' => 'update', 'id' => 1, 'document' => ['stock' => 8]],
    ['action' => 'create', 'id' => 3, 'document' => ['sku' => 'C', 'stock' => 2]],
    ['action' => 'upsert', 'id' => 4, 'document' => ['sku' => 'D', 'stock' => 0]],
], ['refresh' => 'wait_for', 'require_alias' => true], chunkSize: 500);

if ($result['errors']) {
    // items 与输入顺序一致。记录失败项，再决定是否重试。
    foreach ($result['items'] as $item) {
        $detail = reset($item);
        if (isset($detail['error']) || $detail['status'] >= 300) {
            report(new RuntimeException('Bulk failed for ID ' . ($detail['_id'] ?? '?')));
        }
    }
}
```

`execute` 支持 `index/create/update/upsert/delete`，返回 `succeeded`、`failed`、`errors`、`items` 和累计 `took`。仅 `index` 可省略 `id`，`delete` 不带 `document`。删除缺失文档的 404 计为失败。`upsert` 在原始响应中对应 `update`。

- 单一操作可用 `indexMany/createMany/updateMany/upsertMany`，每行省略 `action`。`deleteMany` 直接接收 ID 列表。
- 默认每 500 条提交一次。大批量导入可将生成器传给 `executeBatches`，用 `foreach` 逐批消费结果，开始迭代才会发送请求。逐项失败会继续下一批，参数或传输异常中断执行，已成功的写入不会回滚。

按条件操作接受单个 ES 查询子句。请先核对命中范围，必要时用 `max_docs` 限制数量。

```php
$query = ['term' => ['sku' => 'D']];
$options = ['refresh' => true, 'max_docs' => 1];
$updated = $docs->updateByQuery($alias, $query, ['stock' => 1], $options);
$deleted = $docs->deleteByQuery($alias, $query, $options);
```

支持 `term/terms/ids/exists/range/prefix/match/match_phrase/nested/bool`。拒绝空条件、`match_all`、纯排除条件和多目标名称。`must/filter` 与 `should` 混用时必须显式设置 `minimum_should_match`。更新用参数化 Painless 替换指定顶层字段。两种操作均同步执行，`refresh` 只接受布尔语义。超时或响应包含失败项时抛出 `Lowell\EsQueryBuilder\Document\ByQueryException`，可从 `$e->response` 查看部分执行结果。

### 索引和别名

| 管理器 | 方法与行为 |
|---|---|
| `IndexManager` | `create` 可传 `settings/mappings/aliases`。`exists/get/getMapping/getSettings/refresh` 用于检查和刷新。`putMapping/putSettings/delete` 先读取别名元数据，只接受单个物理索引。 |
| `AliasManager` | `add/remove/exists/get/indexesFor` 的首个参数均为别名。`indexesFor` 对缺失别名返回 `[]`。`update` 接受 ES 的 `add/remove` 动作列表，拒绝 `remove_index`。 |

新索引建好、灌数并核验后，调用 `$aliases->switchTo('demo_products', 'demo_products_v2')`。管理器先读取绑定，再用一次 `_aliases` 请求移除旧关联并添加新关联，保留旧索引及已有的过滤、路由等配置。若多个旧绑定的配置冲突，需用第三个参数显式指定。宿主应串行执行同一别名的切换，并在删除旧索引前确认读写正常。

### 缓存与接入

- 写入后管理器会清理进程内 mapping 并更新 Laravel 查询缓存版本。别名查询还会跟踪 mapping 返回的物理索引版本。需要立即通过搜索读到结果时，单条和批量写入可用 [`refresh=wait_for`](https://www.elastic.co/docs/reference/elasticsearch/rest-apis/refresh-parameter)，或在整批导入后调用 `$indices->refresh($index)`。
- 按条件写入和刷新通过索引元数据解析别名。缺少元数据读取权限时只能保证请求名失效。使用原生客户端、跳过 mapping 加载或在包外切换别名时，请对相关名称调用 `QueryBuilder::clearIndexCache($name)` 和 `QueryBuilder::clearMappingCache($name)`。常驻进程在其他进程切换映射后也要重新加载 mapping。
- 工厂创建的适配器可直接传给四个管理器的构造函数。`EsClientInterface` 保持原样。自定义只读客户端可继续用于查询，需要写入时可在 Laravel 中另行绑定 `Contracts\DocumentClientInterface` 和 `Contracts\IndexClientInterface`。

## 使用边界（摘要）

- 业务文档装配、同步调度、mapping 设计和分析器运维由宿主负责。
- 查询构建器不支持 `join` / `union` / `lock`。
- nested 参数名+值须同一 `whereNested`；已是 keyword 的字段不要再拼 `.keyword`。
- 完整边界说明见 [`examples/README.md#使用边界说明`](examples/README.md#使用边界说明)，硬约束见 [`spec/global/constraints.md`](spec/global/constraints.md)。

## 集群节点故障切换

```env
ES_HOSTS=http://es1:9200,http://es2:9200,http://es3:9200
# 留空则 retries = 节点数（跨节点重试）
# ES_RETRIES=3
ES_NODE_RESURRECT=true
# ES 8.x / 9.x 每隔 N 秒通过 /_nodes/http 刷新节点列表，0 表示关闭（默认）
ES_SNIFF_INTERVAL=0
# ES 7.x：原生 sniff on start
ES_SNIFF_ON_START=false
```

行为说明：
- 请求失败时官方 Transport 将节点标 dead，并在 `retries` 内切换下一节点
- 8.x / 9.x 在 `ES_NODE_RESURRECT=true` 时对故障节点发起 `HEAD /` 探活（支持 Basic Auth），恢复后重新加入轮询
- `ES_SNIFF_INTERVAL>0`（8.x / 9.x）会探测集群 HTTP 发布地址并合并进节点池。探活和嗅探请求使用 Guzzle，连接与总请求超时均为 2 秒，沿用主客户端的 TLS 校验配置

**软嗅探的适用条件**：`/_nodes/http` 返回的是集群自己看到的 `publish_address`。ES 跑在 Docker、
k8s 或 NAT 之后时，该地址（如 `172.20.0.2:9200`）对应用侧通常不可路由。本包会在合并前对每个嗅探
到的地址做一次带超时的 `HEAD /` 探测，不可达的直接丢弃，因此不会再把请求打进黑洞；但探测本身有成本，
**只有在应用与 ES 处于同一可路由网段、且集群节点会动态增减时才建议开启**。固定节点列表直接写
`ES_HOSTS` 即可，保持 `ES_SNIFF_INTERVAL=0`。

## 测试

CI 对 7.17.29、8.15.3、8.19.0、9.0.0、9.6.0 分别安装相同主次版本的 PHP 客户端，运行单测、真实集群集成测试及 MySQL 端到端测试。另有最小生产依赖检查，验证 SDK 9 在没有完整 Laravel 框架和 Testbench 的环境下能创建客户端及探活组件。

**请使用独立的测试数据库和集群。** 集成测试会重建测试表及索引，包括 `ES_DEFAULT_INDEX` 指定的索引。开启联调需设置 `ES_INTEGRATION=1`、`ES_PASSWORD` 和 `DB_*`，并安装 `pdo_mysql`。可设置 `ES_TEST_SERVER_VERSION`（如 `9.6.0`）校验实际服务端版本及 SDK 主次版本。

```bash
cp .env.testing.example .env.testing   # 仅填写测试环境的连接信息
composer install
composer test:unit
# 测试其他集群版本时，在独立测试副本中执行 composer require "elasticsearch/elasticsearch:8.19.*" -W 等
composer test:integration              # Docker ES @9200
composer test:e2e                      # MySQL(13306) 灌数 → ES → 查询构建器全链路
```

密钥只放 `.env.testing`（已 gitignore）。  
E2E 会在 `estest` 库创建 `esqb_product*` 表并写入 12 条商品，同步到索引 `lowell_esqb_e2e_product`。

## 目录

| 路径 | 说明 |
|------|------|
| `src/EsQueryBuilderIntegrated.php` | 旧版兼容入口 |
| `src/Query/` | 查询构建器、字段映射、条件校验、DSL 编译及查询执行 |
| `src/Document/`、`src/Index/` | 单文档、批量及条件操作，索引与别名管理 |
| `src/Pagination/`、`src/Iterators/` | 普通分页、游标分页、Scroll 和顺序迭代 |
| `src/Cache/` | 查询缓存键、索引版本、锁和重试 |
| `src/Client/`、`src/Contracts/` | 官方客户端适配和节点管理 |
| `config/` | Laravel 配置 |
| `examples/` | 完整实例：SQL→索引→同步→查询，见 [`examples/README.md`](examples/README.md) |
| `tests/` | Unit + Integration |
| `spec/global/` | 扩展全局约束（后续任务必读） |

## 约束

硬约束见 [`spec/global/constraints.md`](spec/global/constraints.md)。
