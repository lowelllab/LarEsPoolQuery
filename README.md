# lowell/laravel-es-query-builder

Laravel 风格的 Elasticsearch 查询构建器，支持链式 DSL、分页、缓存和 nested 查询。ES **7.17、8.x、9.x** 共用查询和[文档与索引管理](#文档与索引管理) API。使用 [PIT、SQL、ES|QL、向量和语义检索](#高级查询与版本能力) 前可检查部署能否使用对应功能。

## 安装

**[v2.2.0 正式版](https://github.com/lowelllab/LarEsPoolQuery/releases/tag/v2.2.0)** 支持 PHP ^8.2 和 Illuminate 11、12、13。使用 Laravel 13 至少需要 PHP 8.3。

升级前请查看[升级与回滚指南](UPGRADE.md)和[变更记录](CHANGELOG.md)。从 2.1.0 升级时，重点核对未确认写入、脚本字段的缓存隔离和分页精确总数。从 2.0.0 升级时，还需检查字段投影、游标续读、索引管理权限和第 9 版结果缓存键。从 1.x 升级时，如果子类覆盖过 `pitIterator()` 或 `clearIndexCacheIn()`，还要先更新签名，否则 PHP 无法加载这些子类。

默认从 [Packagist](https://packagist.org/packages/lowell/laravel-es-query-builder) 安装。按集群主、次版本选择一条 `composer require` 命令，再发布配置。

```bash
# ES 9.6、8.19、7.17
composer require "lowell/laravel-es-query-builder:^2.2" "elasticsearch/elasticsearch:9.6.*"
# composer require "lowell/laravel-es-query-builder:^2.2" "elasticsearch/elasticsearch:8.19.*"
# composer require "lowell/laravel-es-query-builder:^2.2" "elasticsearch/elasticsearch:7.17.*"
php artisan vendor:publish --tag=es-query-builder-config
```

如需精确安装本次发布版本，将 `^2.2` 换为 `2.2.0`。已有配置请手动合并新增项，再执行 `php artisan config:cache` 并重启常驻进程。

需要直接从 GitHub 安装时，先执行 `composer config repositories.lar-es vcs https://github.com/lowelllab/LarEsPoolQuery.git`。已有该配置的应用可运行 `composer config --unset repositories.lar-es` 切回公共源。离线分发本包时，请按 [v2.2.0 安装指南](docs/releases/v2.2.0.md#安装)校验 ZIP 并配置 Composer artifact 仓库。

官方客户端和 Guzzle 均为运行依赖。**已有应用升级前请在宿主的 `composer.json` 中明确约束客户端版本**，否则 Composer 可能选择比当前集群更新的主版本。建议与服务端主、次版本对齐，部署时使用宿主的 `composer.lock`。

| 服务端 | 官方客户端 | 适配器 | 节点管理 |
|---|---|---|---|
| 7.17.x | 7.17.x | `Elasticsearch7Adapter` | 原生连接池，可开启启动嗅探 |
| 8.x | 8.x | `Elasticsearch8Adapter` | 轮询、探活、可选定期嗅探 |
| 9.x | 9.x | `Elasticsearch9Adapter` | 与 8.x 共用响应处理和节点管理 |

`EsClientFactory::fromConfig()` 和 `wrap()` 根据实际加载的官方 `Client::VERSION` 选择适配器，遇到未知版本会报错。一个 Composer 安装只选择一个官方客户端版本。`wrap()` 也接受自定义 `EsClientInterface` 实例并原样返回。

工厂客户端默认在同一作用域内复用集群信息 30 秒。若服务端和客户端主版本不同，构建器会记录警告以便排查滚动升级。版本比较不额外发请求，也不会自动更换客户端。若服务端拒绝该版本的请求，可能在返回版本信息前就报错。正式部署按上表配对。

### 兼容范围与上游维护期限

下表按 [Laravel 支持策略](https://laravel.com/php/docs/13.x/releases#support-policy) 列出上游期限。实际安装还受宿主依赖、PHP 扩展及 Composer 安全公告约束。

| Laravel | 上游 PHP 范围 | 安全修复截止 | 本包 2.2 验证范围 |
|---|---|---|---|
| 11 | 8.2–8.4 | 2026-03-12 | 保留独立 Illuminate 11 组件验证。全新安装完整框架时 Composer 已因[安全公告](https://packagist.org/packages/laravel/framework/advisories)拒绝解析，建议迁移 |
| 12 | 8.2–8.5 | 2027-02-24 | PHP 8.2、8.5 单测，8.2 完整宿主与真实集群 |
| 13 | 8.3–8.6 | 2028-03-17 | PHP 8.3、8.4、8.5 单测，8.5 完整宿主与真实集群。尚未验证 8.6 |

[PHP 官方安全支持](https://www.php.net/supported-versions.php)对 8.2、8.3、8.4、8.5 分别截止于 2026、2027、2028、2029 年的 12 月 31 日。PHP 8.5 搭配最低版本的 SDK 及传递依赖时可能出现第三方弃用提示，部署建议选择兼容范围内的最新补丁并锁定。

根据 [Elastic 支持周期](https://www.elastic.co/support/eol)，ES 7.17 已于 2026-01-15 结束支持，保留回归用于存量迁移。8.x 的维护和支持分别截止于 2027-01-15、2027-07-15。9.x 的支持截止时间取决于 10.0 的正式发布日期。选型还应核对所用次版本的维护状态。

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

## 仅安装 Illuminate 组件

在 CLI、队列进程或其他 PHP 应用中，安装本包的生产依赖即可使用 `QueryBuilder` 和 `EsQueryBuilderIntegrated`。无需安装完整的 Laravel Framework、Testbench 或定义全局辅助函数。下面的示例从环境变量读取连接配置，用进程内缓存查询第一页。

```php
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Pagination\PaginationContext;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

$client = EsClientFactory::fromConfig([
    'hosts' => array_map('trim', explode(',', getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200')),
    'username' => getenv('ES_USERNAME') ?: null,
    'password' => getenv('ES_PASSWORD') ?: null,
    'cache_repository' => new Repository(new ArrayStore()),
]);
$query = new QueryBuilder($client, 'products', [
    'cache_enabled' => true,
    'pagination_context' => new PaginationContext('/products', ['page' => 1]),
]);
$page = $query->where('status', 1)->orderBy('id', 'asc')->paginate(20);
$rows = $page->items();
```

- 构造器第三个参数优先于 Laravel 的 `elasticsearch.query_builder` 配置，未提供的选项使用包默认值。可通过 `features` 设置高级能力开关。默认仍会请求集群信息和映射，仅预览 DSL 时可设置 `skip_bootstrap=true`。
- `PaginationContext` 的前两个参数为可信路径和允许出现在链接中的查询参数。第三个可选参数独立提供分页输入，例如 `['page' => 2, 'last_sort' => '[101]']`。未提供上下文时使用当前 Laravel 请求，没有请求则默认为 `/` 和第 1 页。显式页码优先。普通分页和游标分页可读取数据并生成链接，渲染 Laravel 模板仍需宿主视图服务。
- 默认 Scroll 令牌依赖 Laravel 请求和会话。独立环境或显式提供分页上下文时，`scrollPaginate()` 需要自定义存储回调，宿主负责按用户和查询隔离 ID 并顺序翻页。独立环境遍历大量数据可直接使用 `pitIterator()`。`autoPaginate()` 达到自动切换 Scroll 的阈值时也需要会话。
- 缓存默认关闭。`cache_repository` 接受 `Illuminate\Contracts\Cache\Repository`，也可对已有客户端调用 `Lowell\EsQueryBuilder\Cache\ClientCache::register($client, $repository)`。读写应使用同一个客户端或连接同一缓存仓库，应用外写入后可调用 `QueryBuilder::clearIndexCache($index)` 使已注册仓库和 Laravel 默认仓库中的该索引失效。没有缓存服务或无法加锁时回源 ES。`ArrayStore` 仅适用于单进程，跨进程应配置共享缓存和锁。

## 条件、按 ID 查找和缓存隔离

```php
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

// $tenantId 取自已认证的当前租户。常驻进程中为每个请求新建构建器。
$query = new QueryBuilder(app(EsClientInterface::class), 'products', [
    'cache_scope' => 'tenant-' . $tenantId,
]);
$query->where('tenant_id', 'term', $tenantId, 'filter')
      ->whereArray(['category_id' => [10, 20, 30]], 'filter', 'in')
      ->select('name_cn as title');

$product = $query->find('123');
$page = $query->withCache()->orderBy('id')->paginate(20);
```

- `whereArray` 的字段键配合 `in`、`not in`、`between`、`not between` 时始终按字段值解析。显式条件可写成 `[['status', 'term', 1]]`。非法三元组和 `null` 会抛出 `InvalidArgumentException`，查缺失字段请用 `whereNull`。
- `newQuery()` 清空本包的普通条件、字段选择、聚合、分页及临时缓存选项。它通过浅克隆保留子类类型、宿主属性、客户端、配置与当前索引。**上例的普通 `where('tenant_id', …)` 会被清空**，每次创建查询都应重新设置。若使用子类统一约束，请在每次执行的 `buildParams()` 中加入授权条件，并覆盖计数和搜索两条路径。构造函数中的普通 where 也会被重置。闭包条件继续复用映射，宿主自定义 `createChildQuery()` 时应保留完整配置和授权上下文。
- `find` 保留当前过滤、路由、字段选择和别名，忽略分页且不改写原查询。已确认物理索引的简单无条件查询保留实时 GET。共享映射失效时重新解析目标。若 GET 命中的 `_index` 缺失或与目标不符，将丢弃这份文档，按原目标重新搜索。带条件、过滤别名或未解析目标也使用 ID 搜索，写后需等 refresh 才能搜到。未命中或结果处理器移除该行时返回 `null`，索引缺失、权限错误、网络异常和不完整响应会抛出。
- `DocumentManager::get()`、`exists()` 等直接操作使用原生 ID 端点。Elastic 的[别名过滤](https://www.elastic.co/docs/manage-data/data-store/aliases)不适用于 GET。按 ID 读写前请独立校验权限。需要强制走搜索的读取应显式传入租户过滤条件。
- `cache_scope` 只划分缓存，数据访问范围仍由授权和查询过滤决定。固定作用域可配置 `ES_CACHE_SCOPE`，动态租户、角色或权限版本请逐个构建器传入字符串或整数。启用缓存后，最终搜索请求和需要单独执行的分页计数请求会参与计算缓存键，包括子类 `buildParams()` 注入的条件。
- 工厂创建的客户端按连接与凭据指纹、可用的集群 UUID 和作用域隔离结果。自行包装的 SDK 和自定义客户端仅在同一实例内复用。进程内 mapping 缓存也区分客户端与作用域。`clearIndexCache($index)` 和 `clearMappingCache($index)` 会跨作用域使同名目标失效。升级后原有结果缓存按 TTL 自然过期。

### 复用服务端信息

常驻进程可以复用一个客户端，每个任务按权限范围传入 `cache_scope` 并新建构建器。进程内的两类元数据分别按最近最少使用顺序淘汰，客户端释放时一起回收。切换凭据请创建新客户端。结果缓存关闭时，元数据仍可复用。

| `query_builder` 或构造参数 | 环境变量 | 默认值和范围 |
|---|---|---|
| `server_info_ttl` | `ES_SERVER_INFO_TTL` | 工厂连接 30 秒，`wrap()` 和第三方客户端 0 秒。仅复用有有效版本和集群 UUID 的响应 |
| `server_info_cache_max_entries` | `ES_SERVER_INFO_CACHE_MAX_ENTRIES` | 每客户端 32 项，区分连接指纹和作用域 |
| `mapping_cache_ttl` | `ES_MAPPING_CACHE_TTL` | 300 秒。过期后按需重新获取，手动载入的字段规则不受影响 |
| `mapping_cache_max_entries` | `ES_MAPPING_CACHE_MAX_ENTRIES` | 每客户端 64 项，另区分集群 UUID 和索引名或别名 |

以上设置接受非负整数。容量或 TTL 设为 `0` 时关闭对应的跨构建器复用。禁用 Mapping 复用后，`newQuery()` 首次推断字段时才重新加载，后续普通条件、闭包和 `whereArray()` 共享这次加载。显式 `term` 等不触发推断。TTL 从请求开始计算，读取时取写入与当前配置中较短的期限，命中不续期。容量按每次访问的配置执行，同一客户端建议使用相同限额。宽映射可以调小容量，条目数不能直接换算成内存上限。跨进程版本校验与写后失效仍生效，已编译的条件不会自动改写。

```php
$stats = QueryBuilder::metadataCacheStats($client);
$m = $stats['mapping']; // 另一项为 server_info
$hitRate = $m['hits'] / max(1, $m['hits'] + $m['misses']);
```

统计只包含当前进程内该客户端的数值。可对两次采样求差，跟踪命中、未命中、容量淘汰 `evictions`、访问时过期 `expirations`、主动失效 `invalidations` 和禁用复用 `bypasses`。`entries` 是当前占用的槽位，包含加载中和未再次访问的过期条目。一个构建器可能多次检查元数据，实际 ES 请求次数请使用 `request` 事件统计。

- `getHealth()` 表示上次检查结果。`checkESHealth()` 始终实时请求并刷新信息，失败时返回 `false`，清除该客户端的版本缓存，当前构建器绕过结果缓存。`skip_bootstrap` 还会跳过 mapping，普通查询请保持关闭。
- 有效期内后台切换集群或滚动升级可能暂时无法被发现。需要即时感知时设置 `0`，切换后调用 `checkESHealth()` 并重新构造查询。常驻进程应复用客户端，每次请求新建构建器。`newQuery()` 和闭包继承现有上下文，不发起新的版本检查。

### 跨索引查找与导出

一个读别名可以覆盖多个物理索引，同一个 `_id` 也可以命中多篇文档。原有 `find()` 保留首条命中的语义，改变排序可能改变结果。若业务要求 ID 唯一，请使用 `findUnique()`。

```php
$query = app(QueryBuilder::class)->useAlias('products')->withIndexMetadata();

// 在当前 ES 查询范围内精确判重。重复时抛出 UnexpectedValueException。
$product = (clone $query)->where('tenant_id', 'term', $tenantId)->findUnique($id);

foreach ($query->pitIterator(pageSize: 500, strict: true) as $row) {
    // 同一个 ID 来自不同物理索引时，可据此区分。
    $key = [$row['_index'], $row['_id']];
}
```

- `findUnique()` 通过一次 ID 搜索读取最多一条正文和精确总数，保留查询条件、路由和投影，忽略构建器的分页位置。它遵循搜索刷新时机。无命中或唯一命中被宿主处理器过滤时返回 `null`。多条命中或无法确认总数时抛错。判重在 `processResults()` 过滤之前完成，租户等限制应放入 ES 查询。处理器可以过滤掉命中，但交付时必须保留原始 `_id`，不能复制行。请勿混用折叠、分片切片或提前终止。
- `withIndexMetadata()` 显式添加命中的物理索引名，适用于列表、按 ID 查找、分页和 PIT。默认关闭，`newQuery()` 会重置。开启后需要命中提供 `_index`，投影结果不能占用同名键。缓存和默认 Scroll 令牌会区分两种输出。物理索引名可能包含内部信息，只在允许显示它的场景开启。
- 使用自定义路由或跨索引重建时，请优先用全局唯一的业务键标识记录。不要仅凭 `_id` 合并导出行。

### 自定义字段裁剪与结果缓存

`find()` 和列表读取都执行 `processResults()`。按 ID 查找时传入单条命中的 `hits.hits` 结构，默认不附加分页排序字段。若覆盖了 `processResults()`，普通查询、完整结果和分页默认跳过结果缓存，映射缓存仍可用。这样即使不同角色使用完全相同的搜索请求，也不会复用另一角色已经处理的记录。

若相同策略下的结果可以安全共享，在子类中覆盖以下方法。示例中的角色和权限版本由宿主根据当前登录身份提供。

```php
protected function resultCacheScope(): ?string
{
    return json_encode(
        [$this->role, $this->permissionVersion, 'product-projection-v2'],
        JSON_THROW_ON_ERROR,
    );
}
```

每次读取都会重新获取标识，并结合具体类名、`cache_scope`、最终请求和数据版本生成缓存键。若还依赖用户、门店或单独的字段授权，请一并纳入标识。自定义处理器返回 `null` 或空白标识时回源。仅覆盖 `buildParams()` 的子类继续按最终请求隔离缓存。缓存标识不能代替访问控制，敏感字段应尽量在 ES 字段投影阶段排除。

## 复用查询、聚合与脚本字段

`where()`、`select()`、`orderBy()`、`take()`、`distinct()` 等链式配置会保留在构建器中。`first()` 的单条限制、`first($columns)` 和 `get($columns)` 的临时列选择只对本次读取生效。`aggregate()` 和 `count($field)` 不会向后续搜索写入聚合，即使请求失败也不会留下临时指标。

**省略列参数会沿用已有投影。** 如需主动选择全部字段，用 `select('*')`。调用 `select()`、`select([])`，或给 `get`、`first`、`find`、`paginate`、`simplePaginate`、`cursorPaginate` 显式传入展开后为空的列列表，会在读取结果缓存或发出搜索前抛出 `InvalidArgumentException`。`throw_exceptions=false` 也不能关闭这个检查。动态字段白名单没有交集时，应用应直接返回空结果或拒绝请求。

```php
$columns = array_values(array_intersect($requestedFields, $allowedFields));
if ($columns === []) {
    return collect();
}
return $products->get($columns);
```

Fiber 中的 `get()` 会在读取前复制构建器，按请求发起时的字段别名和脚本字段处理响应。仍建议每次请求使用独立构建器，避免多个调用方交替修改同一查询。

**字段选择和宿主扩展。** `select('name,price')` 请求一个含逗号的字面字段，选择两列请写 `select('name', 'price')`。`true`、`false` 也可作字段名。搜索、分页和 PIT 将列列表放入正文 `_source`，可通过 `toDslJson()` 检查。简单物理索引的 `find()` 使用实时 GET 和 `_source_includes`。字段名含逗号、需要处理排除规则或关闭正文时，改用受 ID 约束的搜索，写入需等 refresh 才可见。

- 子类 `buildParams()` 可设置 `$params['body']['_source'] = ['includes' => ['name', 'price'], 'excludes' => ['price']]`。此时 `select('*')` 和 `select('name', 'price')` 都只能取到 `name`。对象和子路径取更窄的范围。允许列表交集为空或指定 `_source=false` 时仍交付命中元数据，正文关闭。无法安全求交的通配符组合会抛出 `InvalidArgumentException`。顶层 URL 选项 `_source_includes`、`_source_excludes` 仍按逗号分隔，字段名含逗号请用正文数组。
- 请把查询条件统一放入 `body.query`，需要查询字符串时使用 `query_string` 子句。顶层 `q` 会覆盖正文查询，二者并存时构建器会在复用结果缓存和发送该请求前拒绝执行。`_source` 只约束返回的文档正文。授权过滤、脚本字段和聚合可见范围仍由宿主控制。

`select('profile.name as person', 'profile.age')` 会向 ES 请求两个原始路径，把 `name` 提到顶层 `person`，同时保留 `profile.age`。显式 `null` 会保留，缺失的路径不生成别名。`items.sku as codes` 按 ES 返回的对象数组顺序收集存在的值。需要逐项保留多个字段之间的对应关系时，请直接选择完整的 `items`。

别名支持 `field as name` 和 `field name`。请给具体路径指定单个顶层名称，避免使用通配符、点号、`_id` 或 `_sort` 作为别名。一个路径不能同时投影成多个名称。输出键重名、父子路径重叠且其中一个改名时，`select()` 会抛出 `InvalidArgumentException` 并保留先前的选择。通配符匹配到额外的同名字段时，在处理响应时抛出 `UnexpectedValueException`。带别名的查询使用独立的投影版本，旧结果缓存会自然到期。

```php
$products = new QueryBuilder($client, 'products');
$products->where('status', 1)->orderBy('id')->select('id as item_id', 'name');

$first = $products->first(['name']);
$stock = $products->aggregate('sum', 'stock', 'total')->first()['total']['value'];
$page = $products->paginate(20, 1);
// 第 1 页继续使用 item_id 和 name。total() 表示文档数，与上面的库存总和无关。
```

- `count()` 统计匹配文档，`count('stock')` 使用 `value_count` 统计字段值。多值字段可能贡献多个值，缺少该字段的文档贡献 0。
- `distinct('group')->count()` 和折叠分页在同一请求中用 [cardinality](https://www.elastic.co/docs/reference/aggregations/search-aggregations-metrics-cardinality-aggregation) 估算有值的组数，用 `missing` 检查缺失组。只要有文档没有该字段的索引值，就额外计一组，真实值 `0` 不会与之合并。高基数的 `total()` 仍是估算。页码分页在可读窗口内预读一条判断下一页，请跟随 `nextPageUrl()`。使用 [分组游标](https://www.elastic.co/docs/reference/elasticsearch/rest-apis/collapse-search-results#collapsing-with-search-after) 时，只能按折叠字段本身排序，不能追加第二个排序字段。
- 聚合统计完整匹配范围，忽略分页、排序、字段投影、脚本返回字段和折叠。子类 `buildParams()` 注入的路由和查询条件仍然生效。对于 `post_filter`，普通计数使用 `size=0` 和 `track_total_hits=true` 的搜索，指标和去重计数则将它作为外层过滤条件，保留原有 should 分组。当 `post_filter` 与外层 `q`、顶层 `knn` 或 `retriever` 同时出现且无法安全限定聚合范围时会拒绝执行。
- `addScriptField()` 的返回值放入 `_fields`，保留 ES 的多值数组。只提取构建器声明的脚本字段。脚本可以和文档字段同名，若投影结果本身占用了 `_fields`，将抛出 `UnexpectedValueException` 以免覆盖。需要同时读取原文档字段时请显式 `select()`，单独请求脚本字段时 ES 可能不返回 `_source`。
- 若子类通过 `buildParams()` 为所有请求追加同一脚本，只有显式声明该字段的查询才能看到它。普通查询、分页、全集切片和默认 Scroll 会话按显式声明的字段名集合隔离，即使最终发给 ES 的请求完全相同。升级时涉及额外返回字段的旧缓存会自然过期，这类默认 Scroll 会话需从第一页重新开始。自定义 Scroll 存储回调应自行隔离投影和调用者。

```php
$row = (new QueryBuilder($client, 'products'))
    ->select('id', 'stock')
    ->addScriptField('double_stock', ['source' => "doc['stock'].value * 2"])
    ->first();
$doubleStock = $row['_fields']['double_stock'][0] ?? null;
```

### 条件与多索引映射

- 条件值为 `null`、范围边界缺失或非有限数时会抛出 `InvalidArgumentException`。查询字段是否存在请用 `whereNull()` 和 `whereNotNull()`。单边范围请用 `where('cost', '>=', 0)`，双边范围请传入两个有效边界。精确匹配支持 `0`、`'0'`、`false` 和空字符串。全文查询、前缀和模糊模式不能留空。原生选项中的 `query`、`value` 和显式 `minimum_should_match` 也会校验。
- 构建器接受有整数或字符串值的 PHP 枚举（`BackedEnum`）。比较、范围、`whereIn()` 和 `whereNestedIn()` 等条件使用枚举的实际值，保留 `0` 和 `'0'` 的类型区别。表示 `now` 等相对日期的枚举与字符串同样绕过结果缓存。Carbon 等可序列化日期用作范围边界时，构建条件即固定日期值。
- 默认情况下，自动读取 Mapping 失败会抛出异常。`switchIndex()`、`useAlias()` 和 `from()` 切换失败时保留原目标、原映射和已有查询。内置适配器收到错误状态码或无效的完整 Mapping 结构时也会报错，包括外部 SDK 8/9 设置了 `setResponseException(false)` 的情形。查询已存在索引内缺失的文档时，`find()` 仍返回 `null`。
- 设置 `throw_exceptions=false` 后，构造或切换时可以暂时保留未就绪的新目标。再次切换到同名目标、健康检查成功或构造依赖映射的条件时会重试。若重试仍失败，依赖映射的条件会抛出异常，避免按错误的字段类型继续查询。直接指定 `term`、`match` 或范围条件时，编译这些条件无需重试 Mapping。执行时若无法核实索引来源，将绕过结果缓存。
- `text` 字段的 `=` 使用 `match`，`!=` 和 `<>` 否定同一匹配条件，可能包含缺失该字段的文档。需要精确比较时使用映射中的 `keyword` 字段。默认 `match` 交给 ES 按字段的 `search_analyzer` 解析，需要指定分析器时显式传 `['query' => $text, 'analyzer' => 'standard']`。
- `in` 和 `not in` 根据迭代顺序取值，稀疏数组、关联键和迭代器中的重复键都不会丢失候选值。`whereIn()` 和 `whereNotIn()` 接受数组，迭代器用 `where('id', 'in', $values)` 或 `whereArray()`。空列表、非标量或非有限数会在请求前被拒绝。含 `index` 或 `path` 键的输入按原生 terms lookup 校验，须提供 `index`、`id`、`path`，可选 `routing`。`whereArray()` 中任一条件无效时不会写入整批条件。
- 多索引别名按字段合并映射。字段类型冲突会阻止依赖类型推断的 `=`、`!=`、`<>`、`match_phrase`。开启自动选择子字段时，类型或 `.keyword` 配置冲突也会阻止 `like` 和 `not like`。其他兼容字段仍可查询。应优先统一映射，或明确指定业务需要的字段和 `term`、`match` 等操作符。显式操作符不能保证不同映射拥有相同的检索语义。
- 字段推断使用当前 ES Mapping。调用 `loadFieldMapping()` 会用手动规则替换自动映射。两种模式下，当前映射缺少的字段均可由 Laravel 的 `es-fields` 配置补充。先按完整索引名或别名选择配置项，没有对应项时才尝试去掉 `elasticsearch.prefix`。例如 `'products' => ['sku' => ['type' => 'keyword']]`。可用完整点路径或嵌套的 `properties` 和 `fields`，已知的映射冲突仍需显式处理。
- Redis、FileStore 等支持锁的共享仓库会初始化 Mapping 及拓扑版本，即使关闭结果缓存也会在首次推断时核对版本。版本键被逐出后会生成新值，避免把过期前后的两次缺失当作同一版本。此过程不写入搜索结果。已编译的条件不会自动重写，切换别名或修改映射后请用 `newQuery()` 重新构造条件，并重新应用业务过滤。

### Mapping 字段别名与 LIKE 空白

如果 Mapping 定义了 `short → title`，且 `title` 是带 `keyword` 子字段的 `text`，`where('short', 'Red')` 会生成 `match`，`match_phrase` 也可以直接用 `short`。查询 `where('short', 'like', 'Red F%')` 时，构建器使用真实存在的 `title.keyword`。读取 `_source` 仍要选择真实字段，例如 `select('title as short')`。

跨索引时会逐个解析字段别名。各来源目标类型兼容时，原生字段别名查询可以继续使用。自动改写到子字段还要求所有来源都声明了该字段且目标路径一致，否则会抛出 `InvalidArgumentException`，避免把未声明别名的来源一起查出。可以统一 Mapping、缩小索引范围，或设置 `like_prefers_keyword_subfield=false` 直接在原字段上匹配。后者对分词文本匹配的是索引词项。更改字段别名指向后，请用 `newQuery()` 重新构建条件。

默认情况下，`like` 和 `not like` 会先用 PHP `trim()` 去掉模式首尾空白。SKU 等字段需要保留这些字符时，可按构建器开启，也可配置 `ES_LIKE_PRESERVE_WHITESPACE=true`。

```php
$stock = new \Lowell\EsQueryBuilder\Query\QueryBuilder($client, 'stock', [
    'like_preserve_whitespace' => true,
]);

// keyword 字段有 'AB'、'AB ' 和 ' AB' 三个值
$trailing = $stock->newQuery()->where('sku', 'like', '% ')->get();       // 仅 'AB '
$leading = $stock->newQuery()->where('sku', 'like', ' %')->get();        // 仅 ' AB'
$other = $stock->newQuery()->where('sku', 'not like', '% ')->get();      // 'AB' 和 ' AB'
```

两种模式都拒绝空串和经 `trim()` 后为空的模式。`%` 和 `_` 分别匹配任意长度和单个字符，输入中的 `*`、`?` 与反斜杠按字面量转义。需要匹配纯空白值时，可对 `keyword` 字段使用显式 `term`。

## 重要行为

| 配置 / 行为 | 说明 |
|-------------|------|
| `force_minimum_should_match`（默认 true） | 顶层存在 should 且没有 must/filter 时，缺省阈值固定为 1，包含 must_not 也适用。纯 should 的显式 0 沿用原规则转为 1。混合条件保留显式阈值 |
| should 语义歧义拦截 | 同组 must/filter 与 should 共存时必须明确指定 `minimum_should_match`。普通查询、PIT 的 `query` 和 `post_filter`、向量过滤都检查已知复合查询中的布尔分组，包括 `constant_score.filter`、`dis_max.queries` 和 `function_score.functions[].filter`。设为 `1` 要求命中至少一项，`0` 表示可选 |
| `expected_version` | 可选，额外检查服务端的完整版本号，和期望值不符时告警 |
| `skip_bootstrap` | 跳过 info+mapping（测试/子查询） |
| `elasticsearch.prefix` | 容器解析 `default_index` 时自动前置；名字已带前缀则不重复拼接 |
| `cache_ttl` | default 策略的基准：复杂查询 = 基准，简单查询 = 6 倍；`cache_strategy=custom` 时直接使用 |
| `like_prefers_keyword_subfield`（默认 true） | 给 `where()` 传入 `like` 或 `not like` 来生成 `wildcard` DSL。text 存在 `.keyword` 时优先使用该子字段，无子字段或配置为 false 时使用原字段 |
| `like_preserve_whitespace`（默认 false） | 开启后保留 `like` 和 `not like` 模式首尾的空白。构造器参数优先于宿主配置 |
| 非法值拦截 | 除 `in`/`not in`/`between`/`not between`（及 date 的 `=` 两元组）外，操作符收到列表值（`['a','b']`）直接抛 `InvalidArgumentException`；选项数组请用关联形态 `['query'=>..., 'operator'=>...]` |
| 非法条件拦截 | 不支持的操作符、`between` 参数个数不对、`dis_max` 传标量、bool 子句名拼错，一律抛 `InvalidArgumentException`，不再静默丢弃条件（丢条件会让过滤失效） |
| `query_string` 转义 | 除保留字符外，还会把大写 `AND`/`OR`/`NOT`/`TO` 降为小写。Lucene 只认大写形态，否则用户输入 `NOT 任意词` 可命中全库 |
| DSL 调试日志 | `ES_LOG_QUERIES=true` 只记录请求结构和缓存状态。未配置 `esdsl` 通道时回退默认通道，日志失败不影响查询 |
| 子查询 | 闭包通过 `newSubBuilder()` 复用映射，映射失效或尚未加载成功时会先尝试恢复 |
| 缓存击穿 | 重试耗尽后回源查询，不返回空集合 |
| `search_after` | 必须 `take()/size > 0`；游标读 `_sort`（`_source` 同名字段不会遮蔽） |
| 缓存失效 | `QueryBuilder::clearIndexCache($index)` 同时失效普通查询、完整结果与分页缓存。复用已有实例也生效 |
| 分页缓存 | 仅缓存记录和总数，页面链接使用当前请求的参数。字段别名不同的查询各自缓存 |
| 深分页 | 普通分页超出 `max_result_window` 时抛异常或按配置告警降级。使用 `searchAfter()` 时请指定稳定排序和正数页大小，游标分页不发送 `from` |
| 越界页码 | 与 Laravel `paginate()` 一致：返回空集，`currentPage()` 如实反映请求页码，不钳制到最后一页 |
| `throw_exceptions` 的边界 | 只覆盖运行时故障（ES 不可达、查询被拒等）。调用方写错查询抛出的 `InvalidArgumentException` 一律原样上抛，不降级、不包装 |
| `scrollPaginate` | 仅支持顺序翻页；默认 session 存储下跳页抛异常 |
| 布尔配置 | `log_queries` / `throw_exceptions` / `cache_enabled` / `skip_bootstrap` / `force_minimum_should_match` / `like_prefers_keyword_subfield` 统一按布尔归一，`.env` 写 `false` 生效 |

## 深分页与并发读取

| 场景 | 推荐入口 | 使用方式 |
|---|---|---|
| 列表需要上一页或跳页 | `paginate(20)` | 页码链接只带普通参数。超过实际末页返回空页，超出 `max_result_window` 默认抛错 |
| 需要页码和上下页，无需总数 | `simplePaginate(20, 1)` | 一次搜索，窗口允许时多读一条判断下一页，不发送计数请求 |
| 列表只向前加载 | `cursorPaginate(20)` | 从首页开始只跟随 `nextPageUrl()`。返回 `null` 表示结束 |
| 顺序处理静态数据 | `new SearchAfterIterator($query->take(500))` | 每次返回一页集合，不读取结果缓存，默认每页 100 条 |
| 导出期间仍有增删改 | `pitIterator(500)` | 同一快照内逐条读取，自动追加 `_shard_doc`，详见 [PIT 快照遍历](#pit-快照遍历) |
| 导出需要固定查询输入并核对命中数 | `pitIterator(500, strict: true)` | 在打开 PIT 前拒绝动态条件，第一页要求精确总数 |
| 跨 HTTP 请求继续同一 Scroll | `scrollPaginate(100, '1m')` | 同一会话使用返回的下一页链接，保留查询条件和页大小 |

```php
// 每次请求都重建相同的授权条件与排序。id 应为可排序且全局唯一的业务字段。
$page = app(\Lowell\EsQueryBuilder\Query\QueryBuilder::class)
    ->where('status', 'term', 1, 'filter')
    ->orderBy('price')
    ->orderBy('id')
    ->cursorPaginate(50);

return ['items' => $page->items(), 'next' => $page->nextPageUrl()];
```

`simplePaginate($perPage, $page, $columns)` 返回 Laravel `Paginator`。用 `hasMorePages()`、`nextPageUrl()` 判断能否继续。它设置 `track_total_hits=false`，仅接受页码，不读写结果缓存。

`paginate()`、`cursorPaginate()` 和 `autoPaginate()` 会比较 `buildParams(true)` 与搜索请求的索引、路由、节点偏好和过滤条件。可确认范围相同的普通查询用一次 `search` 同时取得记录和精确总数，避免在两次请求之间刷新导致页内不一致。精确统计可能增加高命中查询的开销。自定义客户端须返回非负整数或 `{"value": 123, "relation": "eq"}` 形式的 `hits.total`。缺失、下界或与可确定的原始窗口行数不符时，分页会抛错且不缓存，即使设置了 `throw_exceptions=false`。

分组、聚合、计数条件不同或无法确认范围的扩展请求保留独立计数，两次请求仍可能看到不同刷新时刻。单次搜索只保证本次响应内的一致性。游标页需要补读时沿用首批总数，跨页或补读期间仍可能发生变更。需要固定视图时使用 [PIT 快照遍历](#pit-快照遍历)。分页在构建器副本上调用查询和结果处理钩子，跨页统计请使用共享观察器。

页码模式下，`paginate()` 的 `total()` 保留全部匹配数，`lastPage()` 和自动链接只覆盖可读页。窗口为 5、每页 2 条时，默认只链接到第 2 页，直接请求第 3 页抛错。设置 `throw_exceptions=false` 后，第 3 页最多返回 1 条，第 4 页返回空页并保留页码 4。`simplePaginate()` 同样遵守窗口边界。需要读完整个结果集时请改用游标或 PIT。

`cursorPaginate()` 和 `SearchAfterIterator` 从 ES 原始命中推进游标，预读到下一条可见记录才提供后页。下一页从本页最后一条已交付记录的排序值继续，预读行会重读。排序边界相同时会抛出异常，建议在普通游标的排序末尾添加唯一业务键。窗口至少为 2。页大小等于窗口时需要补读，过滤掉记录也可能触发多次搜索。没有 PIT 时，并发修改仍可能改变顺序和总数。

### 从静态数据的断点继续

```php
$query = app(QueryBuilder::class)->useAlias('products')
    ->orderBy('updated_at')->orderBy('sku')->take(500);
if ($savedSort !== null) {
    $query->searchAfter($savedSort);
}
foreach (new \Lowell\EsQueryBuilder\Iterators\SearchAfterIterator($query) as $page) {
    // 先完成这一页的业务写入，再保存 $page->last()['_sort']。
    $savedSort = $page->last()['_sort'];
}
```

`take()` 在此表示每页条数。迭代器保留创建时的查询和起始游标，首次遍历与 `rewind()` 都从同一边界之后读取。要从头读取，先对构建器调用 `clearSearchAfter()->skip(0)` 再创建迭代器。失败后不会再次交付上一页。请从上次已持久化的断点重建查询，保持相同的筛选、权限和排序。数据仍在变化时使用同一 PIT 完成导出，切勿把旧 PIT 的 `_shard_doc` 带到新快照。

### 自定义结果过滤和扫描上限

- `processResults()` 可保序删行和修改业务字段。游标分页和 `SearchAfterIterator` 要求保留每行的 `_id` 和 `_sort`，开启 `withIndexMetadata()` 时还需保留 `_index`。重排、扩行或改写边界会报错。处理器需对同一命中返回稳定结果，不应依赖批次位置或执行写操作。PIT 对每个原始命中调用一次，允许返回空集合或一行，`take(2)` 表示最多交付两条可见记录。
- `cursorPaginate()` 的 `total()` 来自 ES，反映处理器过滤前的匹配范围。普通 `paginate()`、`simplePaginate()` 和 Scroll 按原始窗口切页，过滤后可能返回不足一页甚至零条。请以 `nextPageUrl()` 判断结束。涉及权限或对可见总数有要求的条件应直接放到 ES 查询中。
- `cursor_max_requests` 限制每个游标页的搜索次数，默认 `100`，可用 `ES_CURSOR_MAX_REQUESTS` 或构造器配置调整。包括预读和补读，独立的计数请求不计入。尚未确认后页就耗尽预算时会抛出异常，`throw_exceptions=false` 也不会返回或缓存残缺页。大量数据导出建议使用 PIT。

### 超大整数排序

内置工厂对三个版本的 JSON 响应保留超出 PHP 整数范围的整数，返回精确十进制字符串。普通整数和浮点数保留原类型。处理 [unsigned_long](https://www.elastic.co/docs/reference/elasticsearch/mapping-reference/unsigned-long) 时请原样传递 `last_sort`，不要在 PHP 或浏览器中转成浮点数。优先直接使用下一页链接。已溢出整数范围的浮点游标会被拒绝。

自行构建官方 SDK 7 客户端再调用 `EsClientFactory::wrap()` 时，请在 `build()` 前设置 `->setSerializer(new \Lowell\EsQueryBuilder\Client\Elasticsearch7Serializer())`。默认 SDK 7 可能在适配器收到响应前就丢失精度。使用 `EsClientFactory::fromConfig()` 时已自动配置。

普通 `paginate()` 保留 `$page->last_sort` 供手动续页，请求显式带 `last_sort` 时切换为单向游标。底层 `searchAfter($values)->take(50)->get()` 不预读，调用方负责排序唯一性。游标必须是非空列表并与排序字段个数一致，不能混用 `skip()`。单独 `skip(3)->get()` 从第 4 条起取最多 10 条，`take(0)` 保留默认大小。

设置 `searchAfter()` 时会复制游标值，后续修改原数组中的 PHP 引用不会改变续读位置。数值 `1` 与 `1.0` 视为同一排序位置，字符串 `"1"` 仍独立处理。无效 UTF-8 或 JSON 编码后丢失精度的浮点数会被拒绝，建议使用 `serialize_precision=-1`。恢复游标缓存时会核对排序列数、当前边界、实际交付行和下一页标志，损坏的条目按未命中处理。

`autoPaginate()` 仅在没有游标的首页按总数选择模式。超过 200,000 条时使用 Scroll，正好 200,000 条时仍使用普通页码。启用缓存后，选型只复用同一缓存版本的首页总数，命中普通首页无需再计数。切换时另开 Scroll，以新快照的总数和记录为准，探测页和会话令牌不会写入普通分页缓存。

续页携带 `scroll_token` 才会恢复对应快照，携带 `last_sort` 或显式 `searchAfter()` 时按游标读取，两者不能混用。普通续页始终遵守 `max_result_window`，即使总数跨过阈值也不会进入其他窗口的快照。普通页码本身仍会受前方插入或删除的影响。

Scroll 默认将 ES 原始 ID 保存在 session，链接只传随机 `scroll_token`。令牌绑定会话、用户、连接作用域、实际请求及投影。同查询有多个窗口时必须携带对应令牌。末页或读取异常时会尝试清理，提前退出可调用 `$query->clearScroll($page->scroll_token)`。同一会话可能并发写入时，请在 Laravel 路由上启用 `->block()` 并使用支持原子锁的共享存储。自定义回调继续管理原始 ID，自行保证隔离与顺序。跨请求使用默认会话时请使用工厂创建的客户端，或确保复用同一自定义客户端实例。

## OR 查询的正确写法

如果子类会在 `buildParams()` 中追加授权过滤，`orWhere('tenant', 'A')->where('num', 'term', 3, 'must_not')` 默认仍要求命中租户 A。关闭 `force_minimum_should_match` 时，请显式调用 `minimumShouldMatch(1)` 或将 OR 条件放入独立闭包，避免追加过滤后出现歧义。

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

### 子类追加过滤时保留原分组

对于 `orWhere('category', 'term', 'book')->minimumShouldMatch('75%')`，只有一条 `should`，75% 向下取整为 0。纯 `should` 组仍要求命中一项。若把价格过滤直接加到同一层，满足价格条件的笔也能返回，书籍条件只影响评分。构建器会保留显式百分比。若业务始终要求至少一项，请明确使用 `minimumShouldMatch(1)`。

子类需要给所有查询加上固定条件时，可将原查询放入外层 `must`，再在外层添加 `filter`。搜索和计数沿用相同的过滤规则，原组的阈值和评分均保留。

```php
protected function buildParams(bool $count = false): array
{
    $params = parent::buildParams($count);
    $original = $params['body']['query'] ?? ['match_all' => new \stdClass()];
    $params['body']['query'] = ['bool' => [
        'must' => [$original],
        'filter' => [['range' => ['cost' => ['gte' => 1]]]],
    ]];
    return $params;
}
```

## 嵌套属性多选

按仓库示例的 `product_param` 映射，以下查询筛选蓝色或红色的实木商品。每个属性对应一个 `nested`。属性名和值在同一子对象内匹配，不同属性可以来自不同子对象。

```php
use Lowell\EsQueryBuilder\Query\QueryBuilder;

$query = app(QueryBuilder::class)
    ->where('status', 'term', 1, 'filter')
    ->whereAttributes([
        '颜色' => ['蓝色', '红色'],
        '材质' => ['实木'],
    ]);

$stats = $query->queryStats();
$rows = $query->get();
```

同一个属性有 100 个候选值时，`whereAttributes` 生成一个 `terms` 列表。已知属性结构时优先使用该方法。可用 `whereAttributes($attributes, 'specs', 'key', 'value')` 改写默认路径 `product_param`、属性名字段 `name_cn.keyword` 和属性值字段 `value_cn.keyword`。使用适合精确查询的字段。

更通用的 `whereNestedIn` 支持多个固定条件，默认在外层 `filter` 中查询。固定条件传 `[]` 时只检查候选字段。最后一个参数传 `'must_not'` 表示排除所有包含匹配子对象的父文档。

```php
$query = app(QueryBuilder::class)->whereNestedIn(
    'product_param',
    ['name_cn.keyword' => '颜色'],
    'value_cn.keyword',
    ['蓝色', '红色']
);
```

属性集合及每组候选值不能为空。值按类型去重，保留 `0`、`'0'` 和 `false`。空字符串、`null` 及无效条件抛出 `InvalidArgumentException`。若业务允许不选属性，请在调用前判断。多层 `whereNested` 支持相对路径和完整路径。嵌套内 `whereMultiMatch` 和 `whereQueryString` 的字段列表会自动补前缀，并保留 `^2` 等权重。

已有候选列表时，优先直接调用 `whereNestedIn('attrs', ['code' => 'C'], 'opt', $ids)`，这样 PHP 无需为每个候选创建独立分支。已有的动态条件生成器如果按下面的方式逐项添加过滤条件，可以打开 `merge_nested_terms`。优化器会把整组改写为一个 `nested`，其中 `code = C` 和 `opt in $ids` 必须由同一个子对象满足。

```php
$ids = range(1, 1000);
$query = new QueryBuilder($client, 'products', [
    'optimization' => ['merge_nested_terms' => true],
]);
$query->where(function ($group) use ($ids) {
    foreach ($ids as $id) {
        $group->whereNested('attrs', fn ($item) => $item
            ->where('code', 'term', 'C')->where('opt', 'term', $id), 'should');
    }
}, boolean: 'filter');

$stats = $query->queryStats(); // before.nested_count = 1000，nested_count = 1
```

## DSL 优化与复杂度

两个构建器入口共用优化器。子类 `buildParams()` 追加的条件参与优化、复杂度校验和缓存键计算。默认清理非空 bool 中的空子句，去除重复的简单精确过滤、范围及存在性条件，精简不改变评分的单条件包装。保留根 bool、完整空查询、否定、显式最少命中数及独立的 nested 作用域。聚合、脚本和业务字段值不参与改写。

```php
$pretty = $query->toSql();                       // 格式化的查询体
$compact = $query->toDslJson();                  // 紧凑 JSON
$original = $query->toDslJson(optimized: false); // 本次优化前的查询体
$stats = $query->queryStats();                   // 不执行搜索
$control = (clone $query)->optimizeDsl(false);   // 按原始结构执行对照查询
```

`queryStats()` 顶层计数对应优化后结果，`before` 包含优化前计数。`bool_count`、`nested_count`、`term_count`、`terms_count` 统计查询节点，`terms_values` 统计候选值个数，`leaf_count` 统计叶子子句，`max_depth` 从根查询的 1 开始。只遍历 `query` 与 `post_filter` 的已知查询结构，未知扩展按一个叶子统计。一个显式 `terms` 列表算一个叶子。计数不预测分词、外部 lookup 或 Lucene 重写后的成本。

原生 `knn` 子查询自身算一个叶子，`knn.filter` 中的单个过滤条件或条件列表另行计数。过滤组内 `must` 或 `filter` 与 `should` 共存时，须显式填写 `minimum_should_match`。例如传给 `whereDisMax()` 的向量查询中，`filter` 下的 `terms` 包含两种颜色，`terms_values` 就增加 2。向量坐标、脚本参数和同名业务字段不计入候选数。这个检查限于 `query` 和 `post_filter` 内的查询节点。原生 kNN 仍绕过结果缓存，严格 PIT 仍拒绝该查询。

`dsl_bytes` 和 `optimized_bytes` 分别为优化前后整个 `body` 的紧凑 JSON 字节数，包括排序和聚合。默认 SDK 编码会保留浮点数的小数部分，包括 `1.0`、`0.0` 和 `-0.0`。例如同一查询中把 100 个整数换成对应的整数值浮点数，正文会多 200 字节。可用 `strlen($query->toDslJson())` 核对优化后的预览大小。格式化预览中的缩进不计入阈值。

预览不发送请求，也不拦截或记录告警。`warnings` 仅包含超限指标与数字。执行时按各自请求体检查，包括分页追加的精确计数选项和必要的独立计数。`max_dsl_bytes` 恰好等于正文大小时允许执行，超过上限按 `mode` 告警或拒绝。普通预览不包括 PIT 运行时游标、外层 SDK 参数、HTTP 头和压缩。第三方客户端或自定义序列化器的编码可能不同，此时该值仅作为估算。

配置位于 `elasticsearch.query_builder.optimization`。已发布配置的应用请合并新增配置。也可在构造器第三个参数中局部覆盖。下列阈值仅演示配置方式。

```php
$query = new QueryBuilder($client, 'products', [
    'optimization' => [
        'merge_exact_terms' => true,
        'complexity' => [
            'mode' => 'throw',
            'max_depth' => 12,
            'max_nested' => 20,
            'max_clauses' => 200,
            'max_terms_values' => 10000,
            'max_total_terms_values' => 30000,
            'max_dsl_bytes' => 65536,
        ],
    ],
]);
```

- `enabled` 默认开启，可用 `ES_DSL_OPTIMIZE=false` 关闭改写。`remove_empty_clauses`、`deduplicate_filters`、`simplify_bool` 可独立关闭。默认不会合并多个 nested。
- `merge_exact_terms` 默认关闭。显式开启 `ES_DSL_MERGE_EXACT_TERMS=true` 后，仅在无评分上下文将整组同字段、只需命中一次的简单 `should.term` 合并为 `terms`。需要权重、复杂选项、多个命中或评分时保留原条件。启用前请核对索引 `index.max_terms_count`。
- `merge_nested_terms` 默认关闭，可用 `ES_DSL_MERGE_NESTED_TERMS=true` 单独开启。仅处理无评分上下文中命中一次即可的整组 `should`，要求 2 到 65,536 个分支、相同路径和条件结构，且只有一个简单 `term` 的值变化。计分、独立必选条件、否定、跨字段变化、`inner_hits`、命名查询和带权重的分支保留原状。合并后的候选数仍须符合索引和应用限制。
- `complexity.enabled` 独立控制限制。`ES_DSL_MAX_DEPTH`、`ES_DSL_MAX_NESTED`、`ES_DSL_MAX_CLAUSES` 和 `ES_DSL_MAX_BYTES` 默认留空，此时普通执行跳过复杂度统计。阈值可为非负整数，0 表示不允许该项，超过阈值时 `ES_DSL_LIMIT_MODE=warn` 记录告警，`throw` 在查询前抛出 `InvalidArgumentException`。即使关闭优化或设置 `throw_exceptions=false`，已启用的拦截仍生效。

- `max_terms_values`（`ES_DSL_MAX_TERMS_VALUES`）限制单个显式 `terms` 列表的长度，`max_total_terms_values`（`ES_DSL_MAX_TOTAL_TERMS_VALUES`）限制所有列表的候选总数。二者默认留空。`queryStats()` 的 `max_terms_values` 和 `terms_values` 分别提供这两个统计值。合并产生的列表也参与检查，重复值按实际发送的数量计算。查询外的聚合和 terms lookup 的远端值不计入。

## 高级查询与版本能力

以下是本包使用的请求形式所要求的最低版本。服务端和官方 PHP 客户端必须同主版本，且两者都达到表中的版本。默认适用于 Elastic 标准发行版，未知版本、OSS 和 Serverless 需要宿主提供适合部署的能力判断。

| 能力标识 | 最低版本 | 入口 |
|---|---|---|
| `point_in_time` | 7.17 | `QueryBuilder::pitIterator()`、`PointInTime::iterate()` |
| `es_sql` | 7.17 | `QueryLanguages::sql()`、`sqlRows()`、`closeSqlCursor()` |
| `vector_script_score` | 7.17 | `VectorSearch::exact()`，用余弦相似度精确扫描 |
| `knn_search` | 8.4 | `VectorSearch::knn()`，使用搜索请求的顶层 `knn` |
| `esql` | 8.11 | `QueryLanguages::esql()` |
| `semantic_search` | 8.15 | `VectorSearch::semantic()`，需启用开关和推理服务 |
| `esql_fork` | 9.1 | `QueryLanguages::esqlFork()` |

```php
use Lowell\EsQueryBuilder\Advanced\EsFeature;
use Lowell\EsQueryBuilder\Advanced\QueryLanguages;
use Lowell\EsQueryBuilder\Advanced\VectorSearch;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;

$caps = app(CapabilitiesInterface::class);
$canUseKnn = $caps->supports(EsFeature::KNN_SEARCH);
$canUseSql = $caps->supports('es_sql');
```

`supports()` 检查适配器、版本和部署配置。未知能力返回 `false`，连接失败会抛出原始异常。`assertSupports()` 和不受支持的高级查询会抛出 `Lowell\EsQueryBuilder\Advanced\UnsupportedFeatureException`。版本检查不验证具体字段、账号权限、许可证或实时模型状态。服务端拒绝或返回不完整结果时会抛出异常。

宿主可以在 `config/elasticsearch.php` 的 `features` 下按表中标识关闭能力，例如 `'esql' => false` 也会关闭 `esql_fork`。手动开启不能绕过版本要求。已发布旧配置的应用需手动合并新配置。自定义客户端可以绑定 `CapabilitiesInterface`，使用 PIT、SQL 或 ES|QL 还需实现相应的 `PointInTimeClientInterface`、`SqlClientInterface` 或 `EsqlClientInterface`。原有 `EsClientInterface` 保持兼容。

### PIT 快照遍历

```php
use Lowell\EsQueryBuilder\Query\QueryBuilder;

$rows = app(QueryBuilder::class)->useAlias('products')
    ->where('stock', '>', 0)
    ->select('sku as code', 'stock')
    ->orderBy('stock', 'desc')
    ->pitIterator(pageSize: 200, keepAlive: '2m');

try {
    foreach ($rows as $row) {
        // 处理 $row['code'] 和 $row['stock']
    }
} finally {
    unset($rows);
}
```

调用 `pitIterator()` 时复制构建器，开始迭代时打开目标索引的快照。主索引后续的增删改不影响快照。默认模式下，每一页都会重新计算 `now` 和[外部名单查询](https://www.elastic.co/docs/reference/query-languages/query-dsl/query-dsl-terms-query)，这些输入变化会改变导出集合。每页沿用最新 PIT ID 和完整排序游标，自动补充 `_shard_doc`，不读写普通分页缓存。`take()` 限制总行数。请勿混用 `skip`、外部 `searchAfter`、`preference`、自定义路由、折叠或聚合。需要原始命中数据时可用 `app(\Lowell\EsQueryBuilder\Advanced\PointInTime::class)->iterate('products', $body)`。

PIT 和 SQL 生成器会在读取结束、异常或销毁时尝试释放资源。提前 `break` 且仍持有生成器变量时应及时 `unset`。`keepAlive` 应覆盖处理一页数据所需的时间。参考 [Elastic 快照分页说明](https://www.elastic.co/docs/reference/elasticsearch/rest-apis/paginate-search-results)。

#### 严格导出

对账任务可在开始前确定名单和绝对时间，显式启用 `strict: true`。原始接口 `PointInTime::iterate($index, $body, strict: true)` 支持同一选项。

```php
$batchSkus = ['A', 'B', 'C'];
$cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(DATE_ATOM);
$rows = app(QueryBuilder::class)->useAlias('products')
    ->whereIn('sku', $batchSkus)->where('expires_at', '>', $cutoff)
    ->orderBy('sku')->pitIterator(pageSize: 500, strict: true);
```

- 首次迭代时按最终请求检查 `query`、`post_filter` 和排序，并复制固定值。遇到 terms lookup、相对日期、脚本、随机评分、嵌套排序、`inner_hits` 或未经检查的请求扩展，会在打开 PIT 前抛出 `InvalidArgumentException`。严格检查会保守拒绝含独立单词 `now` 的查询字符串。自定义序列化对象应预先转换成固定 JSON 值。
- 第一页开启 `track_total_hits=true`，精确计数会增加首屏成本。后续页关闭计数，交付每页前检查命中数量、文档 ID 和排序游标。缺页或总数不精确时抛错。自定义 `processResults()` 要保留交付行的 `_id` 和 `_sort`。总数针对 ES 原始命中，`processResults()` 过滤、`take()` 和提前退出会影响交付行数。需要完整文件时先写临时文件，遍历成功后再发布，异常时丢弃临时文件。
- PIT 会检查同一业务排序值内的 `_shard_doc` 是否按指定方向推进，并检查当前页和前一页是否重复。前置排序值变化时允许分片序号回落，跨索引的相同 `_id` 可以分别导出。显式把 `_shard_doc` 放在其他字段前时，会保留末尾的附加排序值并核对两列。严格模式还会核对后续响应中提供的总数是否与首页一致。
- 校验只覆盖客户端可见的请求。别名过滤器、服务端运行时字段和自定义处理器需要宿主保证稳定。名单用于实时授权时，应在权限变化时中止任务，避免沿用过期授权。大名单需评估每页请求体积和 `index.max_terms_count`。

### SQL 和 ES|QL

```php
$queries = app(QueryLanguages::class);
$sql = 'SELECT sku, stock FROM "products" WHERE stock >= ? ORDER BY sku';
foreach ($queries->sqlRows($sql, [10], fetchSize: 200) as [$sku, $stock]) {
    // 按行处理，sqlRows 自动获取后续页面
}

if ($caps->supports('esql')) {
    $table = $queries->esql('FROM products | WHERE stock >= ? | KEEP sku, stock | LIMIT 20', [10]);
    $rows = $table['values'];
}
if ($caps->supports('esql_fork')) {
    $branches = $queries->esqlFork('products', [
        'WHERE stock == 0 | LIMIT 5',
        'WHERE stock > 100 | LIMIT 5',
    ]);
}
```

`sqlRows()` 允许短暂空页。连续收到 32 个仍带游标的空页时抛出 `UnexpectedValueException`，并尝试关闭最新游标。收到数据后重新计数，无游标的末页正常结束。

`sql()` 返回第一页，若响应带 `cursor` 且无需继续读取，请调用 `closeSqlCursor($page['cursor'])`。`esql()` 和 `esqlFork()` 返回包含 `columns` 和 `values` 的原始表格，结果受 ES|QL 行数限制。`esqlFork()` 接收 2 至 8 个分支，`_fork` 标明来源。只使用应用控制的查询文本、索引名和分支，外部值用 `params` 绑定。原始查询中的具体命令由服务端校验。参考 [SQL 游标分页](https://www.elastic.co/docs/reference/query-languages/sql/sql-pagination)和 [FORK 命令](https://www.elastic.co/docs/reference/query-languages/esql/commands/fork)。

### 向量与语义检索

```php
$vectors = app(VectorSearch::class);
$vector = [1.0, 0.0, 0.0, 0.0]; // 必须匹配 embedding 的 dims
$filter = ['range' => ['stock' => ['gt' => 0]]];
if ($caps->supports('knn_search')) {
    $response = $vectors->knn('products', 'embedding', $vector, 10, 100, $filter);
} else {
    $response = $vectors->exact('products', 'embedding', $vector, 10, $filter);
}
$hits = $response['hits']['hits'];

if ($caps->supports('semantic_search')) {
    $semantic = $vectors->semantic('products', 'description', '适合小客厅的沙发', 10, $filter);
}
```

- `exact` 要求 `dense_vector` 字段，过滤后逐条计算 `cosineSimilarity + 1.0`，忽略缺少向量的文档。需要允许脚本评分和高开销查询。示例由应用显式选择精确扫描，大索引建议先缩小范围。
- `knn` 要求可索引的 `dense_vector`，满足 `1 ≤ k ≤ numCandidates ≤ 10000`。过滤在选取候选时执行。两种方式的评分尺度可能不同。三个方法均保留原始 `_score`。
- `semantic` 使用 [`semantic_text`](https://www.elastic.co/docs/reference/elasticsearch/mapping-reference/semantic-text) 的推理端点。确认许可、索引映射和推理服务可用后，在宿主环境设置 `ES_SEMANTIC_SEARCH_ENABLED=true`。默认关闭，包不会自动部署模型。新版 Elastic 将 [`semantic` 查询](https://www.elastic.co/docs/reference/query-languages/query-dsl/query-dsl-semantic-query)列为旧版语法，此处用于兼容 8.15 起的集群。

独立使用时，可将同一个 `$client = EsClientFactory::fromConfig($config)` 和 `$caps = new \Lowell\EsQueryBuilder\Advanced\Capabilities($client)` 传入 `new VectorSearch($client, $caps)`、`new QueryLanguages($client, $caps)` 或 `new PointInTime($client, $caps)`。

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

### 写入重试与幂等性

内置适配器对文档写入、每个 Bulk 分块、按条件写入、索引和别名变更禁用 SDK 自动重放。创建和推进 Scroll、打开 PIT、提交 SQL 和读取 SQL 下一页也只请求一次，响应丢失后应重新开始遍历。普通搜索仍使用客户端的读重试配置。上述防重放策略也适用于用 `EsClientFactory::wrap()` 包装的官方客户端。直接使用 `raw()`、自定义客户端、HTTP 代理和队列自己的重试策略由宿主控制。

**响应丢失时，写入可能已生效。** 客户端会抛出异常，调用方应先核对服务端状态。需要业务去重时用稳定的业务 ID 和 `create`，遇到 409 时核对已有记录。需要防止覆盖并发更新时携带 `if_seq_no` 和 `if_primary_term`。自动生成 ID 的写入、已部分提交的 Bulk 和按条件写入都不宜直接重发。`retry_on_conflict` 只控制 ES 端的更新冲突处理。

`update()` 使用 `if_seq_no` 和 `if_primary_term` 时，省略 `retry_on_conflict` 或将其设为 `0`。与正数重试次数同时传入时，本包会在写请求和缓存失效之前抛出 `InvalidArgumentException`。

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
        if (isset($detail['error']) || !empty($detail['timed_out'])
            || $detail['status'] < 200 || $detail['status'] >= 300) {
            report(new RuntimeException('Bulk failed for ID ' . ($detail['_id'] ?? '?')));
        }
    }
}
```

`execute` 支持 `index/create/update/upsert/delete`，返回 `succeeded`、`failed`、`errors`、`items` 和累计 `took`。仅 `index` 可省略 `id`，`delete` 不带 `document`。删除缺失文档的 404 计为失败。`upsert` 在原始响应中对应 `update`。

- 单一操作可用 `indexMany/createMany/updateMany/upsertMany`，每行省略 `action`。`deleteMany` 直接接收 ID 列表。
- 默认每 500 条提交一次。大批量导入可将生成器传给 `executeBatches`，用 `foreach` 逐批消费结果，开始迭代才会发送请求。逐项失败会继续下一批，参数或传输异常中断执行，已成功的写入不会回滚。
- **每条文档入批时固定内容。** 生成器可以在下一次迭代中修改同一个对象或引用变量。默认模式保留数组正文，普通值数组由 PHP 写时复制，含引用或对象的正文按当时的 JSON 值保存。自定义客户端收到的嵌套对象可能是 `stdClass`，不应依赖原对象类型。每个字段位置的 `JsonSerializable` 在入批时执行一次。

**限制请求体大小并核对写入效果。** 以下示例将每批限制为 500 项和 5 MiB，两个上限同时生效。选项仅由管理器消费。

```php
$options = ['max_bytes' => 5 * 1024 * 1024, 'include_write_effects' => true];
foreach ($bulk->executeBatches($alias, $operations, $options, chunkSize: 500) as $batch) {
    $effects = $batch['write_effects'];
    printf("起点 %d，字节 %d，生效 %d，无变更 %d，效果未知 %d\n",
        $batch['input_offset'], $batch['ndjson_bytes'],
        $effects['applied'], $effects['noop'], $effects['unknown']);
    foreach ($batch['failed_offsets'] as $offset) {
        $item = $batch['items'][$offset - $batch['input_offset']];
        printf("输入位置 %d，状态 %d\n", $offset, reset($item)['status']);
    }
}
```

- `max_bytes` 可用于全部 Bulk 入口，只接受正整数，默认不限制字节数。按未压缩 NDJSON 计量，含元数据、正文、JSON 转义及每行末尾的换行符。恰好达到上限时立即提交。判断能否放入当前批次时最多预读一项，停止迭代不会提交预读项。自定义客户端须原样透传已编码的 JSON 正文行，保留动作行数组。
- 启用字节限制后，`ndjson_bytes` 为本批或全部批次的字节数。启用任一选项后，`failed_offsets` 记录失败项在整个输入中的位置，从 0 开始，忽略迭代器键。`executeBatches()` 另返回每批的 `input_offset`。单项超限、编码或参数错误会抛出 `InvalidArgumentException`，指出出错位置与首个未提交位置。当前批尚未提交，先前批次不会重放。传输中断时应先核对实际结果。
- 单文档的 `index/create/update/upsert/delete` 和所有 Bulk 入口可传 `include_write_effects=true`，在原有返回值中增加 `write_effects`。两项都关闭时维持原返回结构。统计只读取响应，不会额外调用 `exists()`。

| `write_effects` 字段 | 统计口径 |
|---|---|
| `created`、`updated`、`deleted`、`applied` | 前三项分别统计创建、更新和删除，三者之和为 `applied`。同一 ID 多次生效会多次计数 |
| `noop`、`noop_by_action` | 无变更总数及按 ES 动作拆分的 `index`、`create`、`update` 次数。管道丢弃可产生前两种，原值更新可产生最后一种。`upsert` 归入 `update`。不能据此判断文档是否存在 |
| `failed`、`conflicts` | 明确失败及其中的 409 冲突。Bulk 外层 `failed` 和 `failed_offsets` 按逐项错误、非 2xx 状态或显式 `timed_out=true` 统计 |
| `unknown` | 超时、5xx、成功项缺少可信 `result` 等无法确定效果的操作，应先对账 |
| `failed_shards` | 响应明确报告的失败分片次数，可能与已生效操作同时出现 |

在结构完整的批次中，`applied + noop + failed + unknown` 等于操作数。统计新增文档动作请看 `created`。`succeeded` 包括 `noop`，也包括状态为 2xx、无错误和超时但缺少可信 `result` 的项。后者计入 `write_effects.unknown`。单项 408、5xx 或显式超时可能发生在 ES 提交之后，管理器不会自动重放。若响应顶层报告 `timed_out=true` 或 `error`，管理器会使相关缓存失效，抛出 `UnexpectedValueException` 并停止后续批次。

**分批导入时固定物理索引。** `require_alias=true` 要求每个请求都写入别名。若两个请求之间切换别名，它们仍可能写入不同索引。全量重建时建议先创建唯一命名的物理索引，将同一个物理名传给所有工作进程。

```php
// $operations 可以是生成器，每项含 action、id 和相应的 document。
foreach ($bulk->executeBatches($newIndex, $operations, ['require_physical_index' => true], 500) as $batch) {
    if ($batch['errors']) {
        throw new RuntimeException('导入中断，请核对失败项，保留当前线上别名。');
    }
}
$indices->refresh($newIndex);
// 核对总量和关键数据，追平导入期间的增量写入，再由协调进程执行 switchTo()。
```

`require_physical_index` 默认为 `false`，适用于 `execute`、`executeBatches` 和所有 `*Many` 方法，与 `require_alias=true` 互斥。启用后，每个非空分块发出前增加一次索引元数据读取，需要读取索引元数据的权限，自定义写入客户端还需实现 `IndexClientInterface`。别名、缺失目标、无法确认 UUID 或同一次批量调用中 UUID 变化都会阻止发出该批。成功项的 `_index` 也会被核对，发现重定向会清理相关缓存并抛错。

预检与写入是两个请求，无法锁住期间的索引变更，也无法回滚已执行的写入。不要在导入期间复用物理索引名或允许处理管道重定向目标。不同进程或独立的 `execute()` 调用各自记录首次 UUID。详见[重建与别名切换示例](examples/daily-reindex-alias-switch.md)。

按条件操作接受单个 ES 查询子句。请先核对命中范围，必要时用 `max_docs` 限制数量。

```php
$query = ['term' => ['sku' => 'D']];
$options = ['refresh' => true, 'max_docs' => 1];
$updated = $docs->updateByQuery($alias, $query, ['stock' => 1], $options);
$deleted = $docs->deleteByQuery($alias, $query, $options);
```

支持 `term/terms/ids/exists/range/prefix/match/match_phrase/nested/bool`。拒绝空条件、`match_all`、纯排除条件和多目标名称。更新用参数化 Painless 替换指定顶层字段。两种操作均同步执行，`refresh` 只接受布尔语义。

**限定写入范围。** 租户等强制条件放入 `filter`。各层 `must/filter` 与 `should` 混用时必须显式设置 `minimum_should_match`。允许 32 位有符号整数、绝对值不超过 100 的整数百分比、阈值为递增正整数的条件表达式（如 `2<-25% 9<-3`）。混合条件中显式 `0` 允许 should 仅影响评分。`null`、空串和错误格式在发送前会被拒绝。构建器的 bool 和按条件写入的 match 也会校验显式阈值。

**处理部分失败。** 即使收到 HTTP 4xx 或 5xx，也可能已经更新或删除了部分文档。内置适配器识别出包含执行进度和失败项或超时标记的错误响应时，会抛出 `Lowell\EsQueryBuilder\Document\ByQueryException`。从 `$e->response` 读取 `updated` 或 `deleted`、`failures` 和 `timed_out`。HTTP 失败时可用 `getCode()` 和 `getPrevious()` 查看状态及原异常。正常响应中报告超时、失败或缺失必要结果时同样抛出该异常，此时可能没有 HTTP 错误码。

普通请求错误和无法识别的传输失败保留原异常。没有可靠响应时，执行进度可能未知。先按业务 ID 核对已提交的变更，再决定如何补偿，避免直接重放整批请求。异常链和原始失败项可能包含敏感数据，请只记录必要的统计信息。

### 索引和别名

| 管理器 | 方法与行为 |
|---|---|
| `IndexManager` | `create` 可传 `settings/mappings/aliases`。`exists/get/getMapping/getSettings/refresh` 用于检查和刷新。`putMapping/putSettings/delete` 先用 `getIndex` 核对物理索引名、UUID 和别名，只接受单个同名物理索引。 |
| `AliasManager` | `add/remove/exists/get/indexesFor` 的首个参数均为别名。`indexesFor` 对缺失别名返回 `[]`。`update` 接受 ES 的 `add/remove` 动作列表，拒绝 `remove_index`。 |

上述三项管理操作会拒绝别名和数据流，即使它们只有一个底层索引。自定义客户端的 `getIndex()` 需支持 `filter_path`，返回 `settings.index.uuid` 和 `aliases`，没有别名时也要返回空集合。无法读取或确认元数据时停止操作。预检和修改是两个请求，期间请避免并发重建同名索引。

新索引建好、灌数并核验后，调用 `$aliases->switchTo('demo_products', 'demo_products_v2')`。管理器先读取绑定，再用一次 `_aliases` 请求移除旧关联并添加新关联，保留旧索引及已有的过滤、路由等配置。若多个旧绑定的配置冲突，需用第三个参数显式指定。宿主应串行执行同一别名的切换，并在删除旧索引前确认读写正常。

继承已有 `filter` 时，管理器会沿已知查询结构恢复 `match_all: {}`、`match_none: {}` 等空查询对象，并保留 `terms` 的空列表。对于自定义插件、脚本参数等无法从 PHP 数组还原对象形状的内容，切换时请在第三个参数中明确提供完整的 `filter`，用 `(object) []` 表示空对象。

### 缓存与接入

**要求写后立即可搜的应用，建议在写入进程设置 `ES_WRITE_VISIBILITY=searchable`。** 沿用旧配置的应用仍为 `eventual`。该模式下写入成功与搜索可见有时间差，刷新前的搜索可能把旧记录重新缓存到下一次失效或 TTL 到期。

| 环境变量 | 适用范围 | 可选值 |
|---|---|---|
| `ES_WRITE_VISIBILITY` | Laravel 容器解析的文档与批量管理器 | `eventual`（默认）、`searchable` |
| `ES_WRITE_REFRESH` | 单文档和每一批 Bulk | `wait_for`、`true`、`false` |
| `ES_BY_QUERY_REFRESH` | 按条件更新和删除 | `true`、`false` |

两个刷新变量默认均不设置。`eventual` 下单次选项优先，批量导入也可在结束后调用本包的 `$indices->refresh($index)` 统一刷新并再次失效缓存。`searchable` 默认单条和每批 Bulk 使用 [`refresh=wait_for`](https://www.elastic.co/docs/reference/elasticsearch/rest-apis/refresh-parameter)，按条件更新和删除使用 `true`。配置或单次显式关闭刷新都会抛出 `InvalidArgumentException`。关闭索引自动刷新时请设置 `ES_WRITE_REFRESH=true`，避免 `wait_for` 持续等待。

```php
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;

$docs = new DocumentManager($client, visibility: 'searchable');
$bulk = new BulkManager($client, visibility: 'searchable');
```

管理器按每次响应失效缓存，Bulk 按分块生效。搜索可见性只涵盖 ES 已确认的成功项。多批操作不具备事务性，响应丢失、分片错误或缓存故障时仍需对账。刷新等待计入请求超时预算。

#### 查询依赖

- 结果缓存默认关闭。启用后解析最终搜索和计数请求中的 `terms lookup`，一起追踪主索引、外部名单及各自的物理来源。名单可用别名，读取其映射需要元数据权限。无法解析名单、明确使用 `skip_bootstrap` 的 lookup、动态索引、相对时间如 `now-1d/d`、随机评分及无法可靠分析的查询都会绕过结果缓存。该规则也适用于完整结果切片和分页。
- `whereDisMax()` 和 `buildParams()` 中的 `query`、`post_filter` 可在子查询位置混用数组、普通 `stdClass` 和原生 `Illuminate\Support\Collection`。布尔校验、复杂度统计、优化和依赖解析使用同一份查询结构。例如 `['bool' => collect(['filter' => [$lookup]])]` 中的名单更新也会使旧缓存失效。自定义序列化对象、集合子类等用作查询节点或复合查询选项时，请先转成固定的 JSON 数据结构，否则构建器会拒绝执行。脚本参数和普通字段值不会作为子查询遍历。
- 每次读取都会重新核对依赖版本，未命中后在锁内复查。原生 Laravel 仓库对单机 Redis 的 PhpRedis、Predis 连接分批使用 `MGET`，每批最多 256 个键。FileStore 合并仓库调用，底层仍逐文件读取。集群连接、带标签的仓库、自定义仓库或存储沿用逐键路径。版本缺失仍需原子初始化或加锁复查，批读异常时绕过结果缓存。仓库中待补偿的版本键单独恢复，其他键仍可批读。读取期间相关键再次失效且补偿未完成时，本次请求绕过结果缓存。
- 默认允许从已缓存的完整结果切片。调用 `cacheFullResult(false)` 或选择 `cacheStrategy('no_full')` 会同时停用完整结果的读写，仍可命中分页缓存。要关闭本次查询的所有结果缓存，请用 `withCache(false)`。
- 解析器只能看到请求内容。若相对时间或外部数据依赖隐藏在 ES 端过滤别名、lookup 文档值、脚本或宿主处理器中，请对相关查询使用 `withCache(false)` 或在依赖变更时显式失效。结果缓存不能代替授权校验。
- 使用相同缓存仓库和前缀的进程可共享映射版本。通过本包修改索引、映射和别名后，其他进程会在新建构建器、空查询首次推断字段或构建缓存快照时重新检查版本。更新已有文档或删除文档时，管理器更新结果版本并清理本进程的映射。
- 已有文档经 `update()`、同 ID 的 `index()` 或 Bulk 写入新增字段时，读端会在首次推断缺失或仅部分索引已映射的字段时，核对物理来源的写入版本。首次没有可比快照或版本变化时会重新读取 Mapping，版本不可读时直接回源。普通已映射字段不增加这次检查。此机制要求读写双方共享支持锁的缓存仓库（如 Redis 或 FileStore），即使 `withCache(false)` 也生效。已编译的条件保持原样，请用 `newQuery()` 重新构造条件。手动 Mapping 由调用方维护。

- `get()`、`paginate()` 与 `cursorPaginate()` 共用缓存策略。`short` / `hot` 为 60 秒，`medium` 为 300 秒，`long` / `cold` 为 3600 秒。`custom` 使用 `cacheTTL()` 指定的秒数。默认策略下简单查询使用基准 TTL 的 6 倍，复杂查询用基准 TTL。第 9 版结果缓存键包含最终字段投影、有效 TTL 和依赖版本。旧键按原 TTL 过期。
- 结果缓存只保存数组、标量和 `null`，命中时重建标准集合及分页状态。可以保留 [Laravel 13 的缓存反序列化限制](https://laravel.com/php/docs/13.x/upgrade#cache-serializable_classes-configuration) `cache.serializable_classes=false`。自定义集合子类、含对象、资源或引用的结果会正常返回，但不会写入结果缓存。
- 可给单个缓存条目配置 `cache_max_rows` 和 `cache_max_bytes`，对应 `ES_CACHE_MAX_ROWS` 和 `ES_CACHE_MAX_BYTES`。两个选项各自默认 `null`，表示不限制。接受非负整数，例如 `1000` 行和 `1048576` 字节。实际行数或字节数超过上限时完整返回查询结果，跳过写缓存。等于上限仍可缓存，行数上限为 0 时只允许空结果，字节上限为 0 时所有条目均超限。
- 先检查行数，再校验纯数据并计算字节。字节统一按 `strlen(serialize($payload))` 计算，包括分页状态，Redis 的编码和压缩可能改变实际占用。不同上限使用不同的结果键，未配置上限时沿用旧键。这些限制控制写缓存的大小，不会改变 ES 的查询窗口，也不能限制首次读取的内存占用。
- 单独淘汰索引版本键后，首次读取或失效都会生成新的随机版本。Redis 通过 Lua 原子初始化和递增，其他支持锁的存储在锁内复查版本。结果缓存取得锁后复查，等待耗尽时直接查 ES 且不覆盖持锁者的数据。默认最多等待 3 轮，初始 200 毫秒，逐轮翻倍，单轮上限 1 秒。可配置 `ES_CACHE_RETRY_MAX`、`ES_CACHE_RETRY_DELAY`（微秒）。
- 多进程部署建议使用同一 Redis 缓存和锁连接。缓存驱动不支持锁、版本读取失败或缓存不可用时直接查询 ES。缓存写入失败不会重放搜索。搜索超时、分片失败和部分响应会报错，不写入缓存。
- 宿主配置缓存后，`updateByQuery()`、`deleteByQuery()` 和 `IndexManager::refresh()` 在请求前后各读取一次别名绑定，保留原始请求的过滤和路由。结束时合并两次读到的物理索引与别名并轮换结果版本。部分失败、超时或响应丢失也会执行失效。需要写完即可搜到时请设置 `visibility=searchable` 或在目标稳定时显式刷新。
- 配置缓存仓库后，`IndexManager::create()` 和可能触发自动建索引的文档写入都会核对绑定，使请求名、实际物理索引和模板添加的别名对应的结果与 Mapping 一起失效。`result=created` 只能确认文档是新增的，因此即使物理索引已存在，新增文档也会多一次 `getAlias()`。普通 Bulk 每批合并去重后查询一次，严格物理模式下已确认的写入复用该批预检。即使 ES 拒绝整批文档，也可能已建立空索引。
- Bulk 出现效果未知的项时，删除和严格物理索引写入也会核对实际目标的别名，保留预检时已知的别名，与本批新增项共用一次查询。缺失目标或无法核实绑定时会轮换共享版本。此行为不依赖 `include_write_effects`。只有 409 冲突或删除不存在文档的批次不会触发额外失效。
- `putMapping()`、`putSettings()` 在配置缓存仓库时会在提交后再读取一次物理索引元数据，合并前后两次看到的别名。删除只使用预检时的绑定。建议授予元数据读取权限。无法核实绑定、索引 UUID 改变、写入未确认或检测到并发切换时，管理器可能轮换同一仓库和前缀下的共享版本。无关索引的旧结果也会失效。已有的 Redis 或 FileStore 数据不会被整体清空。
- 两次检查之间的多次切换依赖本包管理器更新共享版本。包外切换、跨仓库写入、传输超时后仍在 ES 运行的任务无法靠这两次检查保证最终可见性。应协调切换时间，待任务完成并刷新后对受影响的物理索引和别名调用 `QueryBuilder::clearIndexCache($name)` 和 `QueryBuilder::clearMappingCache($name)`。使用 `skip_bootstrap` 跳过映射加载时，普通文档或批量写入也应显式覆盖其他读别名。
- 工厂创建的适配器可直接传给四个管理器的构造函数。`EsClientInterface` 保持原样。自定义只读客户端可继续用于查询，需要写入时可在 Laravel 中另行绑定 `Contracts\DocumentClientInterface` 和 `Contracts\IndexClientInterface`。

#### 缓存失效失败与补偿

管理器更新版本失败后会尝试删除版本键。若删除也失败，本进程会标记该仓库的待补偿键。若 Laravel 已绑定 `cache` 服务但无法解析默认仓库，则按写入客户端记录待补偿目标，并发出 `cache.invalidate` 事件，错误类型为 `repository`。该客户端再次取得仓库后，先补偿未确认的版本，仍有失败时绕过结果缓存。未配置缓存的独立宿主无需提供补偿回调。

本地标记不会同步到其他进程，客户端销毁后也可能丢失。需要跨进程恢复时，请把目标名交给独立于故障缓存的持久化队列，恢复期间关闭相关查询的结果缓存。回调可能收到保留值 `_all`，它仅表示共享缓存版本，应原样传给下方补偿方法。切勿把回调参数传给 ES 写入或删除接口。

```php
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

// 在写入客户端上注册。$enqueue 是宿主提供的持久化回调，按连接和目标名去重。
ClientCache::onInvalidationFailure($client, static function (string $target) use ($enqueue): void {
    $enqueue($target);
});

// 在补偿进程中使用同一缓存仓库和前缀。返回 false 时保留任务稍后重试。
$repaired = QueryBuilder::retryCacheInvalidation($client, $target);
```

补偿只处理缓存版本及本地映射，不重新发送写请求。回调失败不会改变 ES 写入结果，宿主应自行监控入队失败。监控事件不含目标名或原始异常。

## 使用边界（摘要）

- 业务文档装配、同步调度、mapping 设计和分析器运维由宿主负责。
- 查询构建器不支持 `join` / `union` / `lock`。
- nested 参数名+值须同一 `whereNested`；已是 keyword 的字段不要再拼 `.keyword`。
- 完整边界说明见 [`examples/README.md#使用边界说明`](examples/README.md#使用边界说明)，硬约束见 [`spec/global/constraints.md`](spec/global/constraints.md)。

## 请求超时与可观测性

Laravel 服务提供者和 `EsClientFactory::fromConfig()` 共用下列配置。已发布过 `config/elasticsearch.php` 的应用需要把新配置合并到 `client`，并在部署时更新配置缓存。

| 环境变量 | `client` 下的键 | 默认值 | 作用 |
|---|---|---|---|
| `ES_CONNECT_TIMEOUT` | `connect_timeout` | 2 秒 | 单次连接上限 |
| `ES_REQUEST_TIMEOUT` | `request_timeout` | 30 秒 | 单次 HTTP 请求上限，包含连接和接收响应 |
| `ES_TOTAL_TIMEOUT` | `total_timeout` | 60 秒 | 一次适配器调用内的主请求、重试和节点探测共享的时间预算 |
| `ES_PROBE_TIMEOUT` | `probe_timeout` | 2 秒 | 每次节点探活或嗅探的上限 |
| `ES_RETRIES` | `retries` | 节点数 | 允许重试的读取操作最多重试几次，设为 `0` 关闭 |
| `ES_OBSERVABILITY_ENABLED` | `observability.enabled` | 未设置 | 默认关闭。提供观察器或日志器后自动开启，显式 `false` 禁用事件 |
| `ES_SLOW_REQUEST_MS` | `observability.slow_ms` | 1000 毫秒 | 耗时达到阈值即标记 `slow=true`，设为 `0` 标记全部请求 |

四个超时值都接受小数秒，范围为 `0.001` 至 `2147483`。客户端使用单调时钟，每次发送前按剩余预算缩短时限。例如单次上限 1 秒、总预算 1.35 秒，第一次读取耗满 1 秒后，第二次最多还有约 350 毫秒。预算用尽后不会再发起下一次请求。建议启用 PHP `ext-curl`，以便 Guzzle 单独控制连接超时。

预算按适配器方法分别计算。分页的搜索、必要的独立计数、游标补读、遍历的每页以及各个 Bulk 分块各有自己的预算。缓存等锁、启动时嗅探和宿主回调等另计。网络超时无法取消已提交给 ES 的任务，也不会覆盖 ES 查询体的 `timeout`。需要长时间运行的导出、刷新或按条件写入应同时调整单次和总上限。`wrap()` 保留外部客户端的传输配置，直接调用 `raw()` 也没有适配器级的总预算和事件。

### 接入日志或指标

在 Laravel 中可直接设置 `ES_OBSERVABILITY_ENABLED=true`，事件将写入默认日志通道。也可以在应用服务提供者的 `register()` 中绑定实现 `__invoke(array $event): void` 的观察器，避免将闭包放进需要缓存的配置文件。

```php
$this->app->singleton(
    \Lowell\EsQueryBuilder\Contracts\TelemetryObserver::class,
    \App\Monitoring\ElasticsearchObserver::class,
);
```

独立使用工厂时，可传入 callable 或 PSR-3 日志器。只提供观察器时，事件只发送给观察器。两者同时提供时会分别调用。回调同步执行，建议只做轻量计数或投递，回调或日志写入抛错不会改变原请求的结果。

```php
use Lowell\EsQueryBuilder\Client\EsClientFactory;

$counts = [];
$client = EsClientFactory::fromConfig([
    'hosts' => ['http://127.0.0.1:9200'],
    'connect_timeout' => 0.5,
    'request_timeout' => 3,
    'total_timeout' => 5,
    'observability' => [
        'slow_ms' => 500,
        'observer' => static function (array $event) use (&$counts): void {
            if ($event['type'] === 'request') {
                $key = $event['operation'] . '.' . $event['outcome'];
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        },
        // 'logger' => $psrLogger,
    ],
]);
$client->info();
```

| `type` | 如何解读 |
|---|---|
| `request` | 每次适配器调用汇总一条。`operation` 是方法名，`outcome` 为 `success`、`partial` 或 `failure`。`duration_ms` 含节点选择与重试，`took_ms` 和 `failed_shards` 来自 ES 响应，缺失时为 `null`。慢请求、部分结果和失败以 `warning` 记录，其余为 `info` |
| `cache` | `cache.get` 和 `cache.paginate` 记录 `hit`、`miss`、`wait`、`fallback`、`error` 或主动绕过 `bypass`。等待事件包含 `wait_ms` 和 `wait_attempts`。绕过时 `reason` 表示 `dynamic_index`、`relative_time`、`dynamic_query`、`unresolved_lookup`、`max_rows` 或 `max_bytes` |
| `cache` | `cache.invalidate` 版本更新失败时发送 `error`，`error_type` 区分 `index_version` 和 `mapping_version`。随后 `recovered` 表示已通过淘汰旧版本完成补偿，`pending` 表示仍待补偿。建索引时扩大失效范围会发送 `fallback`，`reason` 为 `unresolved_bindings` 或 `unconfirmed_write` |
| `query` | 查询层使用兼容性降级时记录 `fallback` 及 `error_type`。分页超出窗口且允许缩小时记录 `query.paginate` 的 `clamped` |

打开观测后，可另外设置 `client.observability.dsl_metrics=true` 或 `ES_DSL_METRICS=true`。工厂客户端的 `search`、`count` 请求事件将附带 `nested_count`、`bool_count`、`leaf_count`、`max_depth`、`term_count`、`terms_count`、`terms_values`、`max_terms_values` 和 `dsl_bytes`。节点统计范围与 `queryStats()` 一致，字节数按该次调用最终 body 的紧凑 JSON 计算，包含运行时 PIT 游标。预览和结果缓存命中不会产生搜索事件，SDK 内部重试也不会重复计数。

开启该选项后，超过已配置的复杂度上限时还会产生 `query.complexity` 事件，携带上述数值和 `warning_count`。`warn` 表示告警，`rejected` 表示拦截。阈值检查发生在读取结果缓存之前。DSL 监控需要额外遍历和编码，默认关闭。字符串请求体、含自定义对象或无法编码的请求体会省略规模指标。事件不包含查询内容。

请求事件还包括最后一次 HTTP 状态 `status`、发送次数 `attempts`、实际重试次数 `retries`、最近一次重试原因 `retry_reason`、探测次数 `probes`、探测失败数 `failed_probes` 和 `budget_exhausted`。例如 `outcome=success` 且 `retry_reason=timeout` 表示超时后恢复。统计 ES 调用量时只计 `request`，缓存命中无需再发搜索请求。

写入告警建议检查 `write_confirmed === false`。此字段在写入全部确认时为 `true`，读取时为 `null`。`transport_outcome` 按最后一次 HTTP 响应记录 `success` 或 `failure`，外部 SDK 不提供状态码时按适配器有无返回判断。即使 HTTP 返回 200，也可能出现以下情况。

| 响应 | 事件 | 建议处理 |
|---|---|---|
| 建索引已确认，但 `shards_acknowledged=false` | `partial` / `partial_response` | 检查索引是否存在、分片分配和就绪状态 |
| Bulk 响应缺少 `items`，无法核对操作 | `failure` / `invalid_response` | 根据业务标识对账，自动 ID 写入可能已成功 |
| Bulk 所有项均为 2xx，但都缺少可信的 `result` | `failure` / `invalid_response` | 检查自定义客户端是否保留各项的实际结果 |
| 单文档或 Bulk 中写入已生效，但响应报告分片失败 | `partial` / `partial_response` | 检查分片健康状态。`applied` 保留已生效次数，`write_confirmed=false` |

未完全确认的写入可能已经部分或全部生效，不能依据此事件自动重放。标准 Bulk 数组请求会核对动作顺序、数量和逐项状态，原始 NDJSON 字符串只验证响应结构。

开启观测后，单文档写入和 Bulk 请求事件自动附带上文所述的 `write_effects`，无需设置管理器的返回选项。整批响应缺失或不可信时取 `null`。例如 ingest 管道丢弃新文档时，可能同时出现 `write_confirmed=true`、`noop=1` 和 `applied=0`。事件仅包含分类和计数，不携带文档、ID 或错误正文。

开启观测后，缓存命中携带实际条目的 `payload_rows`、`payload_bytes` 和 `read_ms`。读取完整缓存后本地切片时报告切片前的条目大小。耗时含缓存读取、校验和集合重建，不含锁等待、指标计算和切片。按 `outcome=bypass` 和 `reason` 汇总超限次数，行数已超限时省略字节数。开启观测或查询日志会增加计算序列化大小的开销。两者关闭且未设置字节上限时无需额外序列化。

Bulk 每个请求按响应项统计 `bulk_succeeded`、`bulk_failed` 和 `bulk_failure_types`（按固定故障类别汇总）。删除缺失文档的子项 404 会计入 `not_found`，即使 HTTP 状态为 200 且顶层 `errors=false`。部分失败标为 `partial`，全部失败标为 `failure`。响应丢失或条目无法解析时不推算计数。事件的 `failed_shards` 汇总子项明确报告的失败分片数。同一分片在多个操作中失败会重复计数，未提供计数时为 `null`。

### 故障处理

- `error_type` 区分 `connection`、`timeout`、`tls`、`authentication`、`authorization`、`rate_limited`、`conflict` 等。401 和 403 应检查凭据与权限。429 应降低并发，按业务幂等性决定是否退避后重试。
- HTTP 200 也可能包含超时、失败分片或部分失败的 Bulk 项。查询构建器拒绝不完整的搜索结果并阻止缓存。批量写入仍需逐项检查结果。`ES_THROW_EXCEPTIONS=false` 只影响支持降级的接口，不能保证所有错误都返回空值。
- 写入超时时，先按文档 ID 或业务唯一键核对结果，尤其要避免重复提交自动生成 ID 的写入。详见[写入重试与幂等性](#写入重试与幂等性)。
- 包内事件和调试日志不输出查询值、索引名、文档、凭据、游标、缓存键或原始异常文本。`toDslJson()` 仍可在受控环境中查看完整 DSL。调用方收到的 SDK 异常可能含敏感信息，记录时需自行脱敏。

## 集群节点故障切换

```env
ES_HOSTS=http://es1:9200,http://es2:9200,http://es3:9200
# 留空时查询跨节点重试次数默认为节点数
# ES_RETRIES=3
ES_NODE_RESURRECT=true
# ES 8.x / 9.x 每隔 N 秒通过 /_nodes/http 刷新节点列表，0 表示关闭（默认）
ES_SNIFF_INTERVAL=0
# 每轮最多探测的非种子地址数、整轮嗅探的秒数
ES_SNIFF_MAX_HOSTS=256
ES_SNIFF_TIMEOUT=5
# ES 7.x：原生 sniff on start
ES_SNIFF_ON_START=false
```

行为说明：
- 读取遇到可重试的连接故障时，官方 Transport 可在 `retries` 范围内切换节点。写入见[写入重试与幂等性](#写入重试与幂等性)
- 8.x / 9.x 在 `ES_NODE_RESURRECT=true` 时对故障节点发起 `HEAD /` 探活（支持 Basic Auth），恢复后重新加入轮询
- `ES_SNIFF_INTERVAL>0`（SDK 8/9）时，`client.node_pool.sniff_max_hosts` 同时限制每轮新发出的非种子地址探测数和保留的探测记录总数，默认 256，必须为正整数。可达与不可达地址共用容量，优先保留可达地址。刷新后移除已经离开拓扑的地址，发现失败时保留种子。种子不占探测缓存容量。
- `client.node_pool.sniff_timeout` 默认 5 秒，允许 0.001 到 2147483 秒。获取节点列表和后续探活共用这段时间。内置 HTTP 客户端对每次请求取本轮剩余时间、`ES_PROBE_TIMEOUT` 和业务总预算剩余时间中的最小值。自行注入的 PSR-18 客户端需自行设置传输超时。SDK 7 沿用原生连接池。

**软嗅探的适用条件**：`/_nodes/http` 返回的是集群自己看到的 `publish_address`。ES 跑在 Docker、
k8s 或 NAT 之后时，该地址（如 `172.20.0.2:9200`）对应用侧通常不可路由。本包会在合并前对每个嗅探
到的地址做一次带超时的 `HEAD /` 探测，不可达的直接丢弃，因此不会再把请求打进黑洞；但探测本身有成本，
**只有在应用与 ES 处于同一可路由网段、且集群节点会动态增减时才建议开启**。固定节点列表直接写
`ES_HOSTS` 即可，保持 `ES_SNIFF_INTERVAL=0`。

## 测试

CI 为 PHP 8.2 / Laravel 12 配置 ES 7.17.29、8.15.3、8.19.0、9.0.0、9.6.0，为 PHP 8.5 / Laravel 13 配置 ES 7.17.29、8.19.0、9.6.0。每组安装相同主次版本的 PHP 客户端，运行单测、真实集群集成测试、Redis 多进程竞争及 MySQL 端到端测试。另在独立目录使用 Composer `--prefer-lowest --prefer-stable` 安装生产组件，矩阵覆盖 SDK 7.17、8.0、8.15、9.0 和 Illuminate 11、12、13。SDK 7.17 所用的 `ezimuel/ringphp` 最低为 1.2.2。

在无 `laravel/framework` 和 `orchestra/testbench` 的独立安装中，`php scripts/check-runtime.php` 默认离线检查客户端创建、闭包和 DSL。`php scripts/check-runtime.php --live` 还会创建临时索引，验证分批写入、过滤读取、分页、缓存命中和写后失效，并在结束时删除索引。此脚本使用进程环境变量，需要显式设置 `ES_INTEGRATION=1`、`ES_HOSTS`、`ES_PASSWORD`，可选 `ES_USERNAME`、`ES_SSL_VERIFICATION` 和 `ES_TEST_SERVER_VERSION`。

**请使用独立的测试数据库和集群。** 集成测试会重建测试表及索引，包括 `ES_DEFAULT_INDEX` 指定的索引。开启联调需设置 `ES_INTEGRATION=1`、`ES_PASSWORD` 和 `DB_*`，并安装 `pdo_mysql`。可设置 `ES_TEST_SERVER_VERSION`（如 `9.6.0`）校验实际服务端版本及 SDK 主次版本。

```bash
cp .env.testing.example .env.testing   # 仅填写测试环境的连接信息
composer install
composer test:unit
# 测试其他集群版本时，在独立测试副本中执行 composer require "elasticsearch/elasticsearch:8.19.*" -W 等
composer test:integration              # Docker ES @9200
php scripts/check-redis-concurrency.php # 需 ext-redis、独立测试 Redis、ES_TEST_REDIS_HOST，可指定 ES_TEST_REDIS_PORT
php scripts/check-write-consistency.php redis # 多进程验证动态 Mapping、外部名单、脚本投影、Bulk 故障、别名切换与补偿
php scripts/check-write-consistency.php file  # 使用共享临时目录中的 FileStore 重跑同一组多进程验证
php scripts/check-nested-scale.php # 10、100、500、1000 个候选，对比展开、自动合并和 whereNestedIn
php scripts/check-alias-cache.php # 同时验证 Redis、FileStore 的别名依赖、版本逐出、写入和切换
php scripts/check-performance-baseline.php # 需测试 Redis、ES_TEST_REDIS_HOST 和 ext-redis，记录缓存命中及 DSL 构建的 P50、P95
php scripts/benchmark-queries.php 150   # 每个场景采样 150 次，使用独立测试集群
composer test:e2e                      # MySQL(13306) 灌数 → ES → 查询构建器全链路
php scripts/probe-pagination.php       # 使用上一步的测试数据核对页码和游标遍历
```

性能脚本使用进程环境变量 `ES_INTEGRATION=1`、`ES_HOSTS`、`ES_PASSWORD`，可选 `ES_USERNAME`。它创建临时索引和 100 条记录，结束后删除索引。每个场景预热 10 次，复用客户端，每次新建构建器读取同样的前 10 条。输出逻辑请求次数、P50/P95 耗时、PHP 峰值增量及回收后的内存差。缓存场景使用进程内 ArrayStore，多进程竞争请单独运行 Redis 脚本。比较前后版本时保持环境和样本数一致。

`RequestResilienceTest` 需要 PHP CLI、`ext-curl`、允许启动子进程和监听本机临时端口，`ES_HOSTS` 请指定单个测试节点。测试代理先收到真实 ES 响应，再延迟向客户端返回，用于验证超时、故障切换和写入次数。401 与 429 由代理模拟，失败分片由真实集群上两个字段类型不同的测试索引触发。

别名基准默认覆盖 1、4、12、50、100 个物理索引。可用 `ES_ALIAS_SIZES=1,4 ES_ALIAS_SAMPLES=5 ES_ALIAS_MUTATIONS=1 php scripts/check-alias-cache.php` 快速验证。对比优化前后时，保持脚本、数据规模、样本数和服务配置一致。Redis 命令按 Laravel 连接事件计数。分别观察复用和新建构建器的 P50、P95、仓库调用、Redis 命令及 ES 请求。计时会受宿主负载影响。

高级查询测试按真实服务端版本验证支持路径和拒绝路径。若测试集群已配置专用文本嵌入端点，可以在 `.env.testing` 设置 `ES_TEST_INFERENCE_ID`，在 ES 8.15+ 执行真实语义索引和检索。该测试向指定端点发送固定示例文本，可能产生推理费用。未设置时只验证语义能力开关及版本判断。

密钥只放 `.env.testing`（已 gitignore）。
E2E 会在 `estest` 库创建 `esqb_product*` 表并写入 12 条商品，同步到索引 `lowell_esqb_e2e_product`。

### 生产部署前验证

请从包含以下脚本的 GitHub 源码检出后执行。Composer 分发包会排除开发脚本和测试。单测覆盖 PHP 8.2–8.5，每组只安装一个 SDK。静态检查在独立目录扫描 7.17 的符号，运行时使用 9.6。

| 验证 | 命令和范围 |
|---|---|
| PHPStan | `sh scripts/check-phpstan.sh` 在安装 SDK 9.6 及开发依赖后对整个 `src/` 执行 3 级检查，对缓存、文档写入、支持类、完整查询模块（含字段解析和 DSL 优化）、分页及观测模块追加 5 级检查 |
| 独立应用 | `sh scripts/check-consumer.sh '8.19.*' 12 --live` 创建临时应用，通过 Composer 安装本包副本和指定 SDK、Illuminate，验证读写、缓存失效及分页。省略 `--live` 只验证安装和加载 |
| Laravel 宿主 | `sh scripts/check-laravel.sh '9.6.*' 13 local --live` 在空目录安装完整框架和当前工作树副本，验证包发现、配置发布与缓存、容器解析、文档增删改查和文件缓存。省略 `--live` 可在不连接 ES 的情况下检查安装和启动 |
| 正式版 ZIP 和回滚 | 将 `dist` 设为仅含[正式版 ZIP 和校验文件](https://github.com/lowelllab/LarEsPoolQuery/releases/tag/v2.2.0)的目录，或在 v2.2.0 源码目录执行 `dist=$(mktemp -d)` 和 `sh scripts/build-candidate.sh "$dist"`。再运行 `sh scripts/check-release.sh '9.6.*' 12 "$dist" --live`。Laravel 12 分别从 v1.0.0、v2.0.0、v2.1.0 升级，Laravel 13 验证 v2.1.0 升级和全新安装。逐个比较 API，保留应用配置及文件缓存，按原锁文件回滚并验证已写数据 |
| 公共源核验 | `sh scripts/check-laravel.sh '8.19.*' 12 packagist:v2.2.0 --live` 在空宿主核对 GitHub 标签、Packagist 元数据、锁文件及实际安装的 dist。默认只查询一次，`ES_PACKAGIST_WAIT_SECONDS` 可设为 0–600 秒。失败时不会回退到本地包或 VCS |
| 已发布标签 | `sh scripts/check-laravel.sh '8.19.*' 12 v2.2.0 --live` 通过 Git 从 GitHub 安装该标签，核对来源、版本及提交，再运行宿主检查。可用 `ES_TEST_EXPECTED_COMMIT` 指定预期的完整提交哈希 |
| 严格 PIT 压测 | `php scripts/check-pagination-load.php 1000000 2000` 写入 100 万条文档，以严格模式按每页 2000 条遍历并逐条核对 ID 和排序值，输出耗时、请求数、PHP 峰值内存及请求延迟分位数 |
| 常驻进程 | `php scripts/check-long-running.php 500` 在同一个 Laravel 容器中模拟连续请求，检查两种作用域、别名切换、对象释放、缓存命中并报告内存变化 |
| 元数据缓存 | `php scripts/check-metadata-cache.php` 分组验证固定、交替、不同租户、混合写入和宽映射。对照实际调用量、缓存统计、PHP 堆和可用时的 RSS，并验证外部字段变更后 TTL 生效 |
| Laravel 队列 | `php scripts/check-queue-worker.php` 启动独立 Redis 队列 Worker，复用同一客户端处理 200 个任务，检查跨进程别名切换、租户文档 ID 和请求数。需要开发依赖、`proc_open`、`ext-redis`、`ES_TEST_REDIS_HOST`，端口 `ES_TEST_REDIS_PORT` 默认 6379 |
| 三节点 TLS | `bash scripts/check-cluster.sh 8.19.0`，也可选择 `7.17.29` 或 `9.6.0`。依赖 Docker Compose v2 以上、Bash、OpenSSL，需预留三个 ES 节点的内存并允许下载镜像与 Composer 依赖 |

独立应用和 Laravel 宿主的 `--live`、嵌套对照、PIT 压测及常驻进程脚本读取进程环境变量 `ES_INTEGRATION=1`、`ES_HOSTS`、`ES_PASSWORD` 和可选 `ES_USERNAME`、`ES_TEST_SERVER_VERSION`、`ES_SSL_VERIFICATION`，仅在独立测试集群运行。每次创建随机测试索引并清理。常驻进程的内存读数用于跟踪趋势，生产环境还需使用实际工作进程和业务负载验证。

[CI 工作流](https://github.com/lowelllab/LarEsPoolQuery/actions/workflows/ci.yml) 在推送 `vX.Y.Z` 标签时通过 GitHub Git 仓库安装该标签，校验远端提交与检出的提交一致。也可在默认分支手动填写 `published_tag`，通过 Laravel 12 回测已有标签。Laravel 13 任务通常遍历 10,017 条文档，每页 777 条，手动勾选 `million_documents` 可对三代 ES 分别运行百万条检查。

推送正式版标签或发布正式版 Release 时，[Packagist 工作流](https://github.com/lowelllab/LarEsPoolQuery/actions/workflows/packagist.yml)独立等待公共源同步，最多 300 秒。版本缺失或提交不匹配会失败。同步成功后，分别使用 SDK 7.17、8.19 和 9.6 在全新的 Laravel 12 应用中验证安装、包发现、配置发布与配置缓存。可在默认分支填写 `published_tag` 手动重验，如 `v2.2.0`。

[Production validation](https://github.com/lowelllab/LarEsPoolQuery/actions/workflows/production.yml) 每周一 UTC 03:23、手动触发或相关路径推送至 master 时运行。路径覆盖 Composer 清单、发布材料、集群与消费端脚本、客户端、文档写入、写入结果判定、观测及元数据缓存。脚本在隔离网络中建立三节点 TLS 集群，验证主机名校验和读重试。测试索引含 1 个主分片和 2 个副本。停机一台后，要求全部分片可用的单条写入返回 503，Bulk 返回 HTTP 200 且对应项为 503。两次均按未知处理，不重放，并独立回读确认两个 ID 不存在。另用新 ID 在两个活动分片上完成写入。节点恢复后，验证连接池重新使用该节点，三个节点各自返回一致的 4 个有序 ID。副本未分配与写入响应中 `_shards.failed` 非零是两种状态。退出时删除本次 Compose 项目和数据卷。

### 复现升级和滚动切换

在 [v2.2.0 源码目录](https://github.com/lowelllab/LarEsPoolQuery/tree/v2.2.0)中构建本地 ZIP，验证从 v2.1.0 升级、回滚以及新旧常驻进程共享缓存的行为。以下示例要求独立的 ES 8.19 测试集群、Redis、`ext-redis` 和 `proc_open`，沿用上面的环境变量及 `ES_TEST_REDIS_HOST`。宿主目录和构建目录都应为空，完成后可移除。

```sh
dist=$(mktemp -d)
hosts=$(mktemp -d)
sh scripts/build-candidate.sh "$dist"
sh scripts/check-release.sh '8.19.*' 12 "$dist" --prepare "$hosts"
sh scripts/probe-release.sh 12 "$hosts"
pair="$hosts/from-v2.1.0"
for store in redis file; do
    php scripts/check-rolling-cache.php "$store" "$pair/stable/vendor/autoload.php" "$pair/candidate/vendor/autoload.php"
done
```

新旧常驻进程轮流读取和写入，验证普通查询跨版本命中、别名切换和写后双向失效、分页重建以及相同 DSL 下的脚本字段投影隔离。旧进程仍保留旧版行为，滚动期间的注意事项见[升级指南](UPGRADE.md)。

### 追踪性能变化

CI 的 PHP 8.5 任务按 ES 版本保存嵌套查询、缓存命中、别名更新和严格 PIT 四组 JSON 样本、`report.json` 与 `summary.md`，可在对应运行的 `performance-es-*` 附件中下载，保留 30 天。常规规模下，使用最近可用的 master 成功任务样本作为参考。仅在 ES、SDK、PHP、Laravel 版本及样本规模相同时显示相对变化。耗时、吞吐和内存只用于观察趋势，命中 ID、缓存过期数据、请求数等正确性断言仍会使任务失败。

解压两次运行的附件后，执行 `php scripts/report-performance.php 当前目录 上次目录` 可离线重新比较，省略第二个目录仅汇总当前样本。

[Optional inference](https://github.com/lowelllab/LarEsPoolQuery/actions/workflows/inference.yml) 仅在 `master` 手动确认后运行，可能产生费用。为 `inference-test` 环境设置 `INFERENCE_ES_URL`（单个 HTTPS 测试节点）、`INFERENCE_ES_USERNAME`、`INFERENCE_ES_PASSWORD` 和 `INFERENCE_ENDPOINT_ID`，并选择匹配的 SDK。必须使用专用测试集群，测试将写入固定示例并删除临时索引。端点缺失或能力不支持时任务会失败。普通 CI 不调用外部推理服务。

## 目录

| 路径 | 说明 |
|------|------|
| `src/EsQueryBuilderIntegrated.php` | 旧版兼容入口 |
| `src/Query/` | 查询构建器、字段映射、条件校验、DSL 编译及查询执行 |
| `src/Document/`、`src/Index/` | 单文档、批量及条件操作，索引与别名管理 |
| `src/Advanced/` | 版本能力判断、PIT 快照遍历、SQL、ES|QL、向量和语义检索 |
| `src/Pagination/`、`src/Iterators/` | 普通分页、游标分页、Scroll 和顺序迭代 |
| `src/Cache/` | 查询缓存键、索引版本、锁和重试 |
| `src/Client/`、`src/Contracts/` | 官方客户端适配和节点管理 |
| `src/Observability/` | 请求预算、事件分发和故障分类 |
| `config/` | Laravel 配置 |
| `examples/` | 完整实例：SQL→索引→同步→查询，见 [`examples/README.md`](examples/README.md) |
| `tests/` | Unit + Integration |
| `spec/global/` | 扩展全局约束（后续任务必读） |

## 约束

硬约束见 [`spec/global/constraints.md`](spec/global/constraints.md)。
