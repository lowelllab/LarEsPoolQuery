# 升级指南

## 从 2.1.0 升级到 2.2.0

从更早版本升级时，请同时检查下方对应的升级项。先备份应用代码、`composer.json`、`composer.lock`、环境变量和已发布的配置。

### 上线前检查

- 按[滚动切换示例](README.md#复现升级和滚动切换)在独立集群验证。普通结果缓存可能跨版本命中，分页会因请求结构变化重新填充。旧进程无法获得新版的脚本字段隔离修复，使用不同可见字段的应用应先隔离旧版缓存作用域或关闭相关查询缓存，并尽快轮换旧 Worker。涉及额外返回字段的默认 Scroll 会话请重新开始。
- 自定义写入客户端应返回与操作一致的结果。例如删除应返回 `deleted`，创建不能返回 `updated`。即便有结果字符串，显式超时、错误和非成功状态也不能作为成功凭据。遇到未确认写入时，先核对实际文档和版本，再决定是否重试。
- 批量文档按入批时的 JSON 值固定。自定义 Bulk 客户端请按值处理内嵌对象。自定义 DSL 容器请先转换为数组、普通 `stdClass` 或原生 Laravel `Collection`。
- 检查使用 Mapping 字段别名的查询。构建器按目标类型推断等值与全文操作。多个来源不能一致地改写到同一子字段时，自动 `like` 和 `not like` 会明确报错。更改 Mapping 后用 `newQuery()` 重新构建查询。
- `like_preserve_whitespace` 默认关闭。SKU 或固定宽度编码需要首尾空格时，先用代表性模式核对命中范围。已发布 Laravel 配置的应用需把该项合并到 `elasticsearch.query_builder`，再设置 `ES_LIKE_PRESERVE_WHITESPACE=true` 并更新配置缓存。检查子类追加的过滤是否保留了 [原布尔分组](README.md#子类追加过滤时保留原分组)。
- `toSql()`、`toDslJson()` 和 DSL 字节统计会保留浮点数的 `.0`。更新依赖精确 JSON 字符串的测试，并复核浮点向量、大量数字候选值的 `max_dsl_bytes` 预算。可先使用 `mode=warn` 观察，再决定是否切换到 `throw`。
- 自定义客户端、代理和分页测试替身需要保留 `track_total_hits=true` 对应的精确 `hits.total`。检查按请求类型统计的监控和断言，普通分页现在通常只发一次搜索，分组与独立计数仍可能发出多次请求。
- 游标请直接沿用生成的链接，浮点排序建议使用 `serialize_precision=-1`。PIT 客户端应保留完整的排序数组，包含 ES 追加的 `_shard_doc`。建议对需固定查询输入的导出启用[严格模式](README.md#严格导出)。

### 安装、验证与回滚

在隔离宿主中保留与集群匹配的 SDK 约束。通过 Packagist 升级时可用以下命令锁定本次正式版。使用 VCS 或离线 ZIP 的应用请按[安装说明](docs/releases/v2.2.0.md#安装)选择来源。

```bash
composer require "lowell/laravel-es-query-builder:2.2.0"
composer audit --locked --no-dev
```

检查锁文件差异，手动合并已发布的配置，执行 `php artisan config:cache` 并重启常驻进程。确认批量写入后的回读、脚本字段可见范围、分页总数和游标续读符合预期后再切换流量。

回滚时还原应用、原始清单、锁文件、环境变量和配置，执行 `composer install --no-dev`，重建配置缓存并重启常驻进程。恢复流量前轮换受影响索引及别名的缓存版本。应用回滚会保留已写入 ES 的数据。

## 从 2.0.0 升级到 2.1.0

先备份应用代码、`composer.json`、`composer.lock`、环境变量和已发布的配置。直接从 1.x 升级时，请同时检查下方的 [2.0.0 升级项](#从-100-升级到-200)，特别是子类方法签名。

### 兼容性检查

1. 检查覆盖 `buildParams()` 的子类。不要同时传顶层 `q` 与 `body.query`。最终搜索参数中的列选择已迁入 `body._source`。宿主字段限制与 `select()` 取交集，空交集关闭正文。原先通过一个含逗号字符串选多列的调用请改用 `select('name', 'price')`。
2. 简单实时 GET 的字段选择改用 `_source_includes`。含逗号字段名或复杂过滤的 `find()` 需要 ID 搜索，请考虑写入后的刷新延迟。自定义查询客户端应保留正文中的字段限制。
3. 结果缓存键从第 8 版升级到第 9 版，旧键自然过期。重启常驻进程，避免仍运行旧代码的进程读取旧结果。回滚前请对受影响的索引和别名轮换缓存版本。
4. 索引更新和删除需要读取索引元数据。自定义 `IndexClientInterface::getIndex()` 必须返回目标物理索引的 UUID 和别名集合。只允许传入具体物理索引名，数据流不再能通过预检。
5. 共用缓存仓库时，请确认写入端能读取别名元数据。新增文档成功后可能多一次 `getAlias()`，普通 Bulk 会合并同一批的目标。自定义客户端应保留响应中的 `_index`、`result` 和 Bulk 状态码，支持按逗号分隔的物理索引名查询别名。无法确认时将扩大失效范围，已确认写入不会重试。
6. 即使关闭结果缓存，Redis 或 FileStore 也可能写入少量 Mapping 和拓扑版本键。请让常驻进程共用仓库与前缀，确保它们可以更新版本。Mapping 容量或 TTL 为 0 时，`newQuery()` 首次推断字段会重新读取映射。检查 `es-fields` 中与目标同名或去掉前缀后匹配的配置，缺少映射时这些规则将参与推断。
7. `SearchAfterIterator` 会保留传入的起始游标。以前依靠自动清空断点从头导出的代码，请先调用 `clearSearchAfter()->skip(0)`。自动分页的后续 Scroll 请求必须携带 `nextPageUrl()` 中的 `scroll_token`。直接调用 `scrollPaginate()` 的单窗口兼容行为不变。
8. 若子类自定义了 `withIndexMetadata()` 或 `findUnique()`，请检查签名兼容性。默认返回字段和 `find()` 语义保持不变。启用物理索引来源时，结果处理器应保留 `_index`，避免投影占用同名键。唯一查找使用搜索接口，需考虑写入后的刷新延迟。
9. 严格 PIT 在仅按 `_shard_doc` 排序时拒绝乱序。SQL 遍历连续收到 32 个仍可续读的空页会中止并尝试清理。请将异常导出视为未完成。
10. 检查 `query` 与 `post_filter` 内的原生 `knn.filter`。布尔组同时使用必选项和 `should` 时，显式设置 `minimum_should_match`。过滤条件会增加子句、嵌套深度和候选计数，已有复杂度阈值可能触发告警或拦截。
11. 单文档和 Bulk 的默认返回结构不变。若监控按固定结构接收请求事件，请允许新增的 `write_effects`，并在整批响应不可信时接受 `null`。统计实际变更用 `applied`，只统计新增用 `created`。管理器返回相同统计需传 `include_write_effects=true`。
12. Bulk 可选 `max_bytes`，使用标准 SDK 编码。自定义客户端或序列化器应保留动作数组，原样发送已编码正文，每行以单个 LF 结束。流式输入可能预读一项，请按已交付批次保存进度，从 0 开始记录位置。失败和效果未知的操作应先对账再决定是否重试。详见[批量操作说明](README.md#批量与按条件操作)。
13. 原生单机 Redis 缓存请确认应用账号可以对版本键执行 `MGET`，否则依赖批读会失败并回源。标签、集群和自定义仓库保留逐键路径。显式 `cacheFullResult(false)` 或 `cacheStrategy('no_full')` 现在也会跳过完整结果切片，请按需检查命中率。

### 试装、部署与回滚

在隔离宿主中保留与集群匹配的 SDK 约束和现有 GitHub VCS 配置。以下命令只请求升级本包，实际依赖变更以 `composer.lock` 差异为准。使用 ZIP 的应用请按 [v2.1.0 发布说明](docs/releases/v2.1.0.md)校验并配置正式版附件。

```bash
composer require "lowell/laravel-es-query-builder:2.1.0"
composer audit --locked --no-dev
php artisan config:cache
```

核对锁文件、宿主字段配置、分页续读和写后缓存，再部署同一份锁文件并重启常驻进程。分批切换期间，依赖别名或外部名单的读写端可能使用不同版本，建议暂时关闭相关查询的结果缓存。

回滚时还原备份的代码、依赖清单、锁文件、环境变量和配置，在宿主执行 `composer install --no-dev` 和 `php artisan config:cache`。按第 3 项轮换受影响的版本，重启常驻进程后再恢复流量。应用回滚不会撤销已写入的文档、Mapping 或别名变更。

## 从 1.0.0 升级到 2.0.0

**先检查子类。** `QueryBuilder` 和 `EsQueryBuilderIntegrated` 的两个方法增加了可选尾参。PHP 在加载覆盖旧签名的子类时就会报错。同步修改覆盖声明和父方法调用，保留以下参数名以兼容命名参数。检查自定义的 `metadataCacheStats()`、`readIteratorPage()`、`retryCacheInvalidation()` 是否与新增方法冲突。

```php
public function pitIterator(int $pageSize = 500, string $keepAlive = '1m', bool $strict = false): \Generator
{
    return parent::pitIterator($pageSize, $keepAlive, $strict);
}

public static function clearIndexCacheIn(string $index, \Illuminate\Contracts\Cache\Repository $cache, ?object $client = null): void
{
    parent::clearIndexCacheIn($index, $cache, $client);
}
```

**保留可回滚的宿主。** 同时备份应用代码、`composer.json`、`composer.lock`、环境变量和两份已发布配置。Laravel 对配置的顶层合并无法补齐已有嵌套项，请按下列步骤手动合并，避免强制覆盖应用配置。先按[正式版说明](docs/releases/v2.0.0.md)在隔离宿主验证升级。切换时重建 `config:cache` 并重启常驻进程。回滚时还原全部备份，使用原锁文件执行 `composer install --no-dev`，重新生成配置缓存并轮换相关结果缓存版本。应用回滚会保留已写入的 ES 数据。v1.0.0 要求 Illuminate 11 或 12，升级过框架的应用还需一并恢复框架版本。

### 逐项检查

1. 如果已发布 Laravel 配置，将 `'visibility' => env('ES_WRITE_VISIBILITY', 'eventual')` 合并到 `elasticsearch.write`。需写后可搜时设为 `searchable`，删除与之冲突的 `refresh=false` 配置和调用，关闭自动刷新的索引使用 `ES_WRITE_REFRESH=true`。重建配置缓存并重启常驻进程。
2. 结果键升级到第 8 版，第 5–7 版条目自然到期。分批部署时先更新所有写入端，完成前暂停依赖别名和外部名单的结果缓存。所有读写端使用同一 Redis 仓库及前缀，重新构造依赖旧映射的查询。回滚前清理受影响目标的版本，避免恢复读取旧结果。
3. 动态索引、相对日期等查询会直接回源，请关注 `cache.get` 和 `cache.paginate` 的 `bypass` 事件。多进程部署参照 [失效补偿](README.md#缓存失效失败与补偿) 接入独立持久化回调，确保重试只更新缓存。
4. 检查子类 `buildParams()` 内的 `query` 和 `post_filter`。同组混用 `must/filter` 和 `should` 时显式指定 `minimum_should_match`，仅用作评分时填 `0`。移除条件值及范围中的 `null`，改用单边比较或 `whereNull()`。条件更新同时传入 `if_seq_no` 和 `if_primary_term` 时，删除正数 `retry_on_conflict`。
5. 检查 `select()` 的别名。点路径别名会生成顶层字段，重复输出名称、同一路径多个名称、覆盖 `_id` 或 `_sort` 的别名会报错。带别名的旧查询结果会自动换键。
6. 默认模式切换到不存在的索引会抛出原异常，并保留原索引。捕获后请先确认目标再继续查询。允许目标暂时缺失的应用可设 `throw_exceptions=false`，目标就绪后再次切换到同名索引或重新创建条件。依赖映射的条件在恢复失败时仍会抛出异常。
7. 使用 `cursorPaginate()` 或 `SearchAfterIterator` 的子类应保持 `processResults()` 输出的顺序、`_id` 和 `_sort`，可以过滤行和调整业务字段。PIT 每个命中仅允许返回零行或一行。游标分页的 `total()` 仍是 ES 端处理前的总数，请使用下一页链接判断结束。若已发布配置，可将 `'cursor_max_requests' => env('ES_CURSOR_MAX_REQUESTS', 100)` 合并到 `elasticsearch.query_builder`。
8. `distinct()` 的总数会包含缺失组，仍按 `cardinality` 估算有值的组数。配合 `search_after` 时只按分组字段排序。需要其他排序时使用页码分页。
9. JSON 中超出 PHP 整数范围的整数现在以十进制字符串交付。保留字符串类型，丢弃旧版本中已经舍入的浮点游标并重新开始遍历。自行包装 SDK 7 时，请在构建客户端之前设置 `->setSerializer(new \Lowell\EsQueryBuilder\Client\Elasticsearch7Serializer())`。详见[超大整数排序](README.md#超大整数排序)。
10. 服务端信息默认从单个作用域改为每客户端最多 32 项，Mapping 默认最多 64 项并在 300 秒后按需刷新。已发布配置可按[元数据配置表](README.md#复用服务端信息)合并三项新配置。需要原有单作用域行为时设 `ES_SERVER_INFO_CACHE_MAX_ENTRIES=1`。按访问量和映射宽度评估额外探测，保留每个租户独立的 `cache_scope`。
11. 如需上报嵌套规模，在 `elasticsearch.client.observability` 中加入 `'dsl_metrics' => env('ES_DSL_METRICS', false)`，并启用观测。升级后请重建配置缓存并重启常驻进程。
12. 升级到 Laravel 13 时先确认 PHP ≥ 8.3，并选择包含 Illuminate 13 支持的本包版本。核对 `CACHE_PREFIX` 和 `REDIS_PREFIX` 在所有读写进程上的实际取值。保留 [Laravel 的缓存反序列化限制](https://laravel.com/php/docs/13.x/upgrade#cache-serializable_classes-configuration)，无需将集合类加入允许列表。自定义 `processResults()` 若需要复用缓存，请返回标准集合，行内只使用数组、标量和 `null`，并按原有要求隔离结果策略。
13. 在独立测试集群中按[兼容范围](README.md#兼容范围与上游维护期限)核对框架、PHP 和 SDK，使用 `sh scripts/check-laravel.sh '9.6.*' 13 v2.0.0 --live` 验证正式版安装，按实际集群和宿主替换 SDK 及框架版本。发布前更新并检查宿主的锁文件，执行 `composer audit`，重新生成配置缓存并重启队列进程。
14. 检查动态投影和无参 `select()`。需要沿用当前字段时省略读取方法的列参数，需要全字段时使用 `select('*')`。空白名单应由应用拒绝或直接返回空结果。请勿将空白名单替换为通配符。
15. 检查原生 PIT、向量过滤里的复合条件。对同时出现 `must` 或 `filter` 和 `should` 的布尔组明确设置 `minimum_should_match`。如果复用可变日期对象，修改日期值后重新构造条件。使用外部 SDK 关闭响应异常时，仍应捕获索引缺失及 Mapping 读取异常。
16. 统一升级共享同一缓存仓库和前缀的读写进程并重启队列。新版缓存键加入共享拓扑版本，旧条目按原 TTL 过期。核对写入账号的别名元数据读取权限，权限受限时更大范围的失效会降低命中率。补偿队列应允许保留目标 `_all`，并原样传给 `QueryBuilder::retryCacheInvalidation()`。详见[缓存失效失败与补偿](README.md#缓存失效失败与补偿)。
17. 普通 PIT 调用保留原有行为。若子类覆盖了 `pitIterator()`，请在签名末尾加入 `bool $strict = false` 并向父类传递该选项。用于对账时，先将业务时间和允许固化的名单转成固定值，再启用[严格导出](README.md#严格导出)。检查首屏精确计数成本与导出失败时的临时文件清理。
18. 已有 `whereNestedIn()` 调用无需更改。若要自动合并符合条件的 nested 过滤组，将 `'merge_nested_terms' => env('ES_DSL_MERGE_NESTED_TERMS', false)` 合并到 `elasticsearch.query_builder.optimization`，按[DSL 优化与复杂度](README.md#dsl-优化与复杂度)核对候选上限和命中集合后再启用。
19. 如果已发布配置，可在 `elasticsearch.client.node_pool` 合并 `sniff_max_hosts`（默认 256）和 `sniff_timeout`（默认 5 秒），仅启用 SDK 8/9 定期嗅探时生效。节点数很多或网络较慢时先核对探测预算。更新配置缓存并重启常驻进程。Scroll 的结果处理器现在绑定到请求副本，需跨请求保留的状态请存入共享服务。
20. 如需控制大条目，在 `elasticsearch.query_builder` 合并 `cache_max_rows` 和 `cache_max_bytes`，默认均为 `null`。设限后使用独立的缓存键，留意切换时的短期回源量。可在测试集群用 `php scripts/check-performance-baseline.php` 记录当前基线。
21. 更新[告警规则](README.md#接入日志或指标)。通过 `write_confirmed === false` 识别未完全确认的写入，同时保留 `outcome` 和 `error_type` 以区分部分成功、超时和异常响应。收到告警后先核对实际写入，避免自动重试。

## 升级到 1.0.0

本指南面向从开发分支、固定提交或本地源码升级的应用。首次接入可直接阅读[安装与快速使用](README.md#安装)。完整变更见 [CHANGELOG](CHANGELOG.md)。

## 1. 在应用中锁定一套依赖

最低环境为 PHP 8.2、Composer 2、Illuminate Cache / Pagination / Support 11 或 12。Laravel 项目对应 Laravel 11 或 12。仅使用自定义客户端的应用也会安装官方 SDK 和 Guzzle 7。使用 SDK 7.17 时检查 `ezimuel/ringphp` 的锁定版本，最低为 1.2.2。

**一份应用依赖只能安装一个官方 SDK。** 先确认目标集群主次版本，在应用的 `composer.json` 中显式约束客户端。三个版本的测试矩阵对应多套独立安装。若要同时访问不同主版本，分别部署安装了对应 SDK 的应用或工作进程。

| 目标集群 | 应用中 `elasticsearch/elasticsearch` 的约束示例 |
|---|---|
| 7.17.x | `7.17.*` |
| 8.15.x / 8.19.x | `8.15.*` / `8.19.*` |
| 9.0.x / 9.6.x | `9.0.*` / `9.6.*` |

在应用的升级分支中记录当前代码提交、配置和 `composer.lock`。若依赖源尚未包含本包，可用 GitHub 标签安装。在已有仓库配置的项目中先检查旧的 `path`、`vcs` 或私有镜像是否指向同一包名和版本。以下示例使用 ES 8.19。

```bash
composer config repositories.lar-es vcs https://github.com/lowelllab/LarEsPoolQuery.git
composer require "lowell/laravel-es-query-builder:1.0.0" "elasticsearch/elasticsearch:8.19.*"
composer show lowell/laravel-es-query-builder
composer show elasticsearch/elasticsearch
composer check-platform-reqs --no-dev
```

若已有依赖源能解析 `1.0.0`，跳过第一条命令。检查锁文件差异，再将应用的 `composer.json` 和 `composer.lock` 一同提交。部署时从该锁文件执行 `composer install --no-dev --prefer-dist --no-interaction`。

高级功能同时受服务端、SDK 版本和部署配置限制。PIT、SQL 和脚本向量检索从 7.17 起可用，顶层 kNN 从 8.4 起，ES|QL 从 8.11 起，语义检索从 8.15 起，ES|QL `FORK` 从 9.1 起。调用前可用 `$query->capabilities()->supports('knn_search')` 检查。未启用的能力会被拒绝。语义检索默认关闭，需另行配置推理端点、字段映射和访问权限。

## 2. 合并配置和查询入口

Laravel 首次发布配置可运行 `php artisan vendor:publish --tag=es-query-builder-config`。已发布过配置的应用请逐项对照 [elasticsearch.php](config/elasticsearch.php) 和 [es-fields.php](config/es-fields.php)，尤其要检查本地覆盖的嵌套数组。保留原有业务字段与连接配置，避免强制覆盖。

| 检查项 | 迁移动作 |
|---|---|
| 服务地址与索引 | 确认 `ES_HOSTS`、`ES_DEFAULT_INDEX` 和 `ES_INDEX_PREFIX`。服务提供者会给默认索引添加尚未包含的前缀。直接传给构建器或管理器的目标请使用实际名称。 |
| TLS | HTTPS 保持 `ES_SSL_VERIFICATION=true`。使用私有 CA 时，在实际运行应用的 PHP 环境中配置证书信任，可通过 `curl.cainfo` 和 `openssl.cafile` 指向 CA 文件。检查种子节点和嗅探地址与证书名称是否匹配。 |
| 连接超时 | 工厂默认连接 2 秒、单次请求 30 秒、总预算 60 秒、节点探测 2 秒。长导出或批量写入应核对 `ES_REQUEST_TIMEOUT`、`ES_TOTAL_TIMEOUT` 和宿主超时。总预算按适配器调用计算。 |
| 探测和节点池 | 工厂在同一客户端和作用域下默认复用服务端信息 30 秒。切换集群时可设置 `ES_SERVER_INFO_TTL=0` 或调用 `checkESHealth()` 刷新。普通查询保留 `ES_SKIP_BOOTSTRAP=false` 以加载映射。只有应用能访问节点公布地址时才启用嗅探。 |
| 观测 | `ES_LOG_QUERIES` 只输出结构摘要。依赖完整 DSL 的日志解析器需改用事件字段。可绑定 `TelemetryObserver` 接收 `request`、`cache` 和 `query` 事件。 |
| 高级能力与写入 | 合并 `features`、`write`、`client.observability` 和 `query_builder.optimization`。需要超限拦截时，先观察 `queryStats()` 和告警，再按业务流量设置阈值与 `ES_DSL_LIMIT_MODE=throw`。 |

原入口 `Lowell\EsQueryBuilder\EsQueryBuilderIntegrated` 可继续使用。换用 `Lowell\EsQueryBuilder\Query\QueryBuilder` 时，同步调整依赖注入、闭包参数和返回类型。旧的实验入口 `get1()` 和 `whereNested1()` 改用 `get()` 和 `whereNested()`。自定义只读客户端继续实现 `EsClientInterface`，需要管理器时请另行提供 `DocumentClientInterface` 和 `IndexClientInterface`。

## 3. 核对查询结果与数据范围

`where(...)->orWhere(...)` 同层混用且缺少显式 `minimum_should_match` 会抛出 `InvalidArgumentException`。下面的查询限定当前租户，且要求商品处于两个状态中的任意一个。示例假设 `tenant_id` 与 `state` 均支持精确匹配，`$tenantId` 来自已认证的上下文。

```php
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Query\QueryBuilder;

$query = new QueryBuilder(app(EsClientInterface::class), 'products', [
    'cache_scope' => 'tenant-' . $tenantId,
]);

$rows = $query->where('tenant_id', 'term', $tenantId, 'filter')
    ->where(fn (QueryBuilder $group) => $group
        ->orWhere('state', 'term', 'active')
        ->orWhere('state', 'term', 'preorder'))
    ->get();
```

若两个候选值只用于同字段过滤，也可用 `whereIn('state', ['active', 'preorder'], 'filter')`。若 `should` 只参与评分，在含有必选条件的同层显式设置 `minimumShouldMatch(0)`。

- **租户和权限**　`cache_scope` 用来隔离缓存，授权仍需通过查询条件或宿主访问控制实施。`newQuery()` 保留客户端、配置、子类和宿主属性，清空普通 `where`、投影、聚合及分页。统一的租户约束应覆盖 `buildParams()` 的搜索和计数路径。每次请求或队列任务都要建立独立构建器。
- **输入**　空候选值列表、无效三元组、非法操作符和错误区间会抛异常，即使设置 `throw_exceptions=false`。缺失字段用 `whereNull()`。当“没有候选值”表示“无权访问任何记录”时，在应用中直接返回空结果，避免删掉过滤条件。
- **字段规则**　`text` 字段的 `=` 使用 `match`，`!=` 和 `<>` 否定同一个匹配条件。需要精确值时显式选择合适的 `keyword` 字段和 `term`。`like` 与 `not like` 默认优先使用现有的 `keyword` 子字段。多索引映射冲突时应统一映射或显式指定查询方式。
- **按 ID 查询**　`find()` 保留过滤、路由、别名和字段裁剪。只有符合条件的无过滤物理索引读取可走实时 GET。过滤别名与受限读取会走搜索，刷新前可能看不到新写入的文档。处理未命中返回的 `null` 和网络、权限、索引缺失异常时应采用不同分支。使用 `DocumentManager` 按 ID 读写前须单独检查权限。
- **统计与展示**　`count()` 统计匹配记录，折叠时返回近似去重数。`count($field)` 使用 `value_count`，多值字段可能贡献多个值。`_id` 与 `_sort` 为结果元数据，脚本值位于 `_fields` 并保留数组。依赖原始 DSL 结构的测试可对比 `toDslJson(optimized: false)` 与 `toDslJson()`。

## 4. 调整分页、缓存和写入策略

- **分页**　`paginate()` 的 `total()` 保留匹配总数，`lastPage()` 与链接只覆盖可读窗口。越过窗口默认抛错，关闭异常后仅返回窗口剩余记录或空页，并保留请求页码。无需总数时用 `simplePaginate()`，它只执行一次搜索且绕过结果缓存。
- **深分页**　`cursorPaginate()` 需要稳定且唯一的排序组合，按返回的 `nextPageUrl()` 续页。并发写入期间的完整导出使用 `pitIterator()`。默认 Scroll 需要 Laravel 请求与会话，升级前的会话请重新开始，后续使用新的 `scroll_token`。
- **缓存**　结果缓存默认关闭。启用后普通查询和分页共用第 5 版键格式，旧条目按原 TTL 过期。默认策略下简单查询按基准 TTL 的 6 倍缓存，若要固定 300 秒，使用 `cacheStrategy('custom')->cacheTTL(300)`。覆写 `processResults()` 的子类默认绕过缓存。仅当相同标识保证相同可见字段时，才通过 `resultCacheScope(): ?string` 返回包含角色与输出规则版本的标识。
- **写后可见性**　单文档和批量操作可选 `ES_WRITE_REFRESH=wait_for`。关闭自动刷新时改用显式刷新。按条件写入只支持布尔型 `ES_BY_QUERY_REFRESH`。在包外写入或切换别名后，对受影响名称执行 `QueryBuilder::clearIndexCache($name)`，并在每个常驻进程调用 `QueryBuilder::clearMappingCache($name)` 或重新加载进程。
- **部分失败**　检查 Bulk 的 `failed` 和每个 `items` 状态，HTTP 200 仍可能包含 404 或 409。按条件写入必须指定有效范围。捕获 `Lowell\EsQueryBuilder\Document\ByQueryException` 时检查 `$e->response` 中的实际进度。传输异常无法证明写入未生效，应按稳定业务 ID 核实已提交内容，再决定是否补写。

## 5. 灰度上线与回滚

1. 在独立测试集群重放代表性查询，逐项对比命中 ID、跨租户不可见记录、总数、字段投影和最后一页。测试专用脚本会创建或删除数据，勿对生产索引或业务数据库运行。
2. 核对部署配置、证书信任和各节点连通性。多进程共享缓存时，确认各实例指向同一数据与锁存储。更新宿主配置缓存，滚动重载队列、Octane 等常驻进程。
3. 先向少量请求开放新版本，观察查询 P95、缓存命中、失败分片、重试和 Bulk 逐项失败数。校验降级路径不会放宽查询范围，再扩大流量。
4. 如需回滚，暂停有冲突的写入，恢复上一版应用制品、锁文件和配置，重载进程并使相关缓存失效。若同时重建了索引，确保旧索引已同步新增写入后，再恢复别名的目标、过滤和路由。代码回退不会撤销已提交的文档、映射或别名变更。
