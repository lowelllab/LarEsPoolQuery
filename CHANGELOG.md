# Changelog

## Unreleased（性能优化与高并发一致性）

### Added
- 新增 `simplePaginate()`，在可读窗口内一次搜索获取记录和下一页标记，无需计数，不使用结果缓存。
- `queryStats()` 新增最大单个 `terms` 列表长度。可分别设置 `max_terms_values` 和 `max_total_terms_values`，默认不限制。
- Bulk 请求事件增加逐项成功数、失败数及分类。新增真实集群查询基准脚本，输出请求次数、延迟分位数和内存变化。

### Changed
- 工厂客户端默认在同一作用域复用有效的版本和集群标识 30 秒。`ES_SERVER_INFO_TTL=0` 关闭复用。`checkESHealth()` 强制重新探测。包装和自定义客户端默认保持逐次探测。
- 普通分页和游标分页在副本上执行，字段投影及窗口独立。页码模式保留匹配总数，`lastPage()` 和链接仅覆盖可达页面。关闭异常后窗口末尾可读不足整页的记录，完全越界时保留原页码并返回空页。
- 分页沿用普通查询的缓存策略，有效 TTL 参与第 5 版缓存键计算。默认策略可能延长简单分页的缓存时间，需固定秒数时使用 `cacheStrategy('custom')`。旧键按原 TTL 到期。

### Fixed
- 版本键被单独淘汰后从随机版本重新开始。Redis 原子更新版本，其他支持锁的驱动在锁内复查。无法读取版本时直接查询 ES。
- HTTP 200 的批量删除缺失项按失败统计。统一识别各代 SDK 的节点耗尽异常，保留底层超时、TLS 和 HTTP 分类。

## Unreleased（查询正确性与执行状态隔离）

### Fixed
- 聚合和字段计数使用独立请求。用户指标 `total` 不再影响普通总数、折叠计数或分页。`first()` 和 `get($columns)` 的临时限制及投影不再污染下一次读取。
- 计数移除脚本返回字段、排序、分页及用户聚合，保留路由与查询条件。子类的 `post_filter` 会限定字段计数、聚合与去重范围。缺失或无效的字段计数将抛出异常。
- 脚本字段值保存在 `_fields` 下，保留数组和同名原字段。`_fields` 与文档投影冲突时明确报错。
- 稀疏数组和重复键迭代器按值生成 `terms` 列表。`whereArray()` 整批校验成功后再应用。
- 多索引映射解析消除了响应顺序依赖。`switchTo()` 继承别名过滤时保留已知查询结构的空对象与候选列表。

### Changed
- `text` 的不等条件现在否定与等号相同的 `match`。显式 `match` 默认遵循搜索分析器，如需指定分析器请传入选项。
- 空候选列表、非法 terms lookup 及依赖冲突映射的自动推断会提前报错。迁移后应按新映射重新构造条件。结果缓存键已升级，旧数据按 TTL 过期。

## Unreleased（数据隔离与写入安全）

### Fixed
- `newQuery()` 和默认闭包片段保留宿主子类、授权及路由，公开新查询切换索引时按配置加载目标映射。普通条件、聚合和分页会重置，强制过滤请通过每次执行的 `buildParams()` 等机制应用。
- 物理索引名改为过滤别名后，旧实例重新使用当前映射。`find()` 丢弃无法确认实际物理名的 GET 命中并用原目标搜索。结果缓存会跟踪重新解析后的物理索引。
- `find()` 也执行 `processResults()`，避免按 ID 读取跳过子类的字段裁剪。默认返回格式不增加排序元数据。
- 嵌套 bool 和按条件写入中的显式 `minimum_should_match` 会校验类型与格式，拒绝 null 等可能使 should 失效的输入。
- 内置适配器将按条件更新、删除的 HTTP 部分失败结果统一为 `ByQueryException`，保留进度、HTTP 状态和原异常。无法判定进度时继续抛出原异常。

### Changed
- 结果缓存键升级，旧条目按 TTL 过期。覆盖 `processResults()` 的子类默认跳过结果缓存，可覆盖 `resultCacheScope(): ?string` 显式声明可共享的权限和输出版本。升级时检查自定义处理器及跨进程的映射失效逻辑。

## Unreleased（批量写入安全与独立运行）

### Added
- Bulk 新增可选的 `require_physical_index`。每批发出前确认物理索引名和 UUID，批次间目标被替换时停止继续写入。严格模式增加元数据读取，已提交的批次不会回滚。
- 两个查询入口都支持未启动 Laravel 的 PHP 程序。新增 `PaginationContext`，可显式传入路径、链接参数和分页输入。默认 Scroll 令牌仍依赖 Laravel 请求和会话。
- 可通过工厂的 `cache_repository` 或 `ClientCache::register()` 按客户端注入 Illuminate 缓存。缓存失效使用同一个仓库，无缓存服务时从 ES 读取。
- 在 CI 增加 Composer 严格校验，以及不安装完整 Laravel 和 Testbench 的最低依赖真实读写检查。`scripts/check-runtime.php` 默认离线，`--live` 在独立测试集群执行。

### Changed
- 排除 `ezimuel/ringphp` 低于 1.2.2 的版本，避免 PHP 8.2 弃用提示。使用 ES 7.17 且锁定旧版 RingPHP 的应用更新本包时需要一并更新该依赖。

## Unreleased（可观测性、超时控制与故障处理）

### Added
- `EsClientFactory::fromConfig()` 新增连接、单次请求、总预算和节点探测超时。默认分别为 2、30、60 和 2 秒。超时支持小数秒，低于 1 毫秒的配置会被拒绝。长时间运行的操作请检查单次和总上限。
- 新增可选的 `TelemetryObserver` 和 PSR-3 日志输出，记录实际发送与探测次数、慢请求、重试原因、响应耗时、失败分片、缓存等待和查询降级。未配置时默认关闭。
- 集成测试覆盖延迟响应、读取切换节点、总预算、自动 ID 写入响应丢失、真实失败分片，以及代理模拟的 401 和 429。

### Changed
- `ES_LOG_QUERIES` 只输出结构摘要。包内日志不再写入完整请求、异常原文和缓存键。已有应用应更新日志解析规则，并合并 `config/elasticsearch.php` 中新增的 `client` 配置。
- 打开 PIT、SQL 首次查询和后续翻页禁用 SDK 自动重放。ES 7.17 失败后的重试计数独立于后续请求。无效的 `ES_RETRIES` 字符串会在构建客户端时抛出异常。

## Unreleased（深分页、缓存一致性与并发控制）

### Added
- 新增 `cursorPaginate()`，只生成下一页链接。与 `SearchAfterIterator` 共用边界检查，跨页排序值重复时明确报错。并发写入期间的完整导出可使用 `pitIterator()`。
- 新增 `ES_WRITE_REFRESH`、`ES_BY_QUERY_REFRESH`，支持独立控制普通写入与按条件写入的可见性。未设置时沿用 ES 默认行为。
- 增加超过一万条记录的分页、写入后刷新、Scroll 响应丢失和 Redis 多进程竞争测试。

### Changed
- 普通页码链接不再携带 `last_sort`。游标、页大小和负偏移的校验更严格，`skip()` 单独使用时保留默认 10 条窗口。分页不再覆盖查询对象原有的字段、页大小和游标。
- 默认 Scroll 会话使用 `scroll_token` 隔离多个窗口，续页请使用 `nextPageUrl()`。请求不自动重放，结束时尝试释放上下文，部署升级前尚未完成的旧会话需要重新开始。
- 缓存键更新，旧结果按 TTL 过期。读请求在写入缓存前拒绝部分响应。普通与分页查询使用有归属的锁、加锁后二次检查及限时回源。Redis 索引版本采用原子递增。

## Unreleased（DSL 优化与嵌套属性筛选）

### Added
- 新增 `whereNestedIn`、`whereAttributes`，同属性多选共用一个 `terms`，不同属性保持独立的 nested 查询范围。
- 新增 `queryStats()`、`toDslJson()` 和 `optimizeDsl()`，支持对比优化前后的 DSL、统计节点与字节、配置复杂度告警及执行前拦截。

### Changed
- 默认精简空子句、重复的简单过滤条件和冗余单条件包装。仅在显式开启时合并无评分的等价精确 OR。`toSql()` 仍输出格式化 JSON，包含子类最终构建的查询体。依赖原始空数组结构的调用者可使用 `toDslJson(optimized: false)`。
- 缓存键按优化后的请求计算，受影响的旧缓存按 TTL 过期。多层 nested 路径不再重复拼接，嵌套多字段查询自动补全字段前缀。

## Unreleased（查询范围、缓存隔离和写入重试）

### Fixed
- 修复 `whereArray` 将三个候选值当作条件三元组并丢失过滤的问题。无效条件和 `null` 改为抛出 `InvalidArgumentException`。
- `find` 保留查询条件、子类过滤、字段投影和别名。仅确认未命中返回 `null`。需要约束查询范围时走搜索，受索引刷新时机影响。
- 结果缓存按最终请求、连接身份、集群和 `cache_scope` 划分，mapping 区分客户端与作用域。未指定大小时从完整缓存读取的默认窗口恢复为 10 条。缓存键格式变化，原缓存按 TTL 过期。
- 内置适配器对文档、Bulk、按条件写入、索引和别名变更关闭 SDK 自动重放。读取保留节点故障切换。写入响应丢失时需先核实结果，再决定是否手动重试。

## Unreleased — 2026-12-19（高级查询和版本能力）

### Added
- 新增 `CapabilitiesInterface`、`EsFeature` 和 `UnsupportedFeatureException`。高级查询按实际服务端和 SDK 版本、客户端接口及部署开关判断可用性。
- ES 7.17 起支持 PIT 快照迭代、SQL 参数绑定与游标分页、基于 `script_score` 的精确余弦检索。两个查询入口都提供 `pitIterator()`。
- ES 8.4 起支持带过滤的顶层 kNN，8.11 起支持 ES|QL，8.15 起支持 `semantic_text` 语义查询，9.1 起支持 ES|QL `FORK` 多分支查询。
- 语义查询默认关闭。已发布配置的应用需要合并 `features`，配置推理端点并显式启用 `ES_SEMANTIC_SEARCH_ENABLED`。测试环境可设置 `ES_TEST_INFERENCE_ID` 验证推理流程。
- 新增三代客户端的高级查询集成测试。覆盖快照期间的并发写入、SQL 游标释放、向量过滤、版本拒绝及部分结果检查。

## Unreleased — 2026-12-19（文档写入和索引管理）

### Added
- ES 7.17、8.x、9.x 共用 `DocumentManager` 和 `BulkManager`。支持单文档读写、乐观并发控制、按条件更新或删除、混合批次、流式分批和逐项错误结果。
- `IndexManager` 支持创建、检查、刷新、更新 mapping 和 settings，以及删除指定物理索引。`AliasManager` 支持查询、增删和切换别名，可保留过滤与路由配置。
- 写入通过独立的 `DocumentClientInterface` 和 `IndexClientInterface` 接入。已有 `EsClientInterface` 和查询入口保持兼容。

### Changed
- 管理器写入后使相关查询缓存和进程内 mapping 缓存失效。别名查询的缓存键包含已解析的物理索引版本。
- 新增真实集群写入测试，覆盖 404、409、批量部分失败、条件写入、别名切换和缓存一致性。

## Unreleased — 2026-12-19（查询构建器模块化）

### Changed
- 增加 `Lowell\EsQueryBuilder\Query\QueryBuilder` 入口。原有 `EsQueryBuilderIntegrated` 继续支持链式调用、旧类型闭包、子类扩展和 Laravel 容器解析。
- 拆分条件构建、字段映射、DSL 校验与编译、查询执行、分页和缓存。普通查询与分页共用计数逻辑。
- 缓存键格式已更新，升级后首次查询会重新填充缓存，原有缓存按原 TTL 过期。
- `searchAfter()` 需要显式排序，`whereNested()` 需要非空路径，`between`、`not between` 和日期等值区间需要使用 `[最小值, 最大值]`。无效输入会抛出 `InvalidArgumentException`。

### Fixed
- `clearIndexCache()` 对分页和复用的构建器生效。不同字段别名的缓存相互隔离，分页链接根据当前请求生成。
- 游标分页跳过按偏移量切片的完整结果缓存，避免重复第一页。总数标记为 `gte` 时不再将命中记录作为完整结果缓存。
- `search_after` 不再受偏移量窗口限制，未排序时业务字段 `sort` 不再被识别为游标。

## Unreleased — 2026-12-19（Elasticsearch 7.17 / 8.x / 9.x）

### Added
- 新增 `Elasticsearch9Adapter`。8.x 与 9.x 共用现代客户端的响应处理和节点池，7.17 保留原生连接池。工厂和 `wrap()` 按官方客户端的版本号选择适配器，自定义 `EsClientInterface` 的方法签名保持不变。
- 构建器复用已有的 `info()` 响应，发现官方客户端与集群主版本不匹配时记录警告。启用 `skip_bootstrap` 时照常跳过。
- CI 增加 ES 7.17、8.15、8.19、9.0、9.6 配对测试，验证实际版本和适配器，并单独检查去除开发依赖后的最小安装。

### Changed（升级注意）
- `elasticsearch/elasticsearch` 和 `guzzlehttp/guzzle` 成为必装运行依赖。宿主升级前请按目标集群约束官方客户端的主次版本，例如 ES 8.19 对应 `8.19.*`。原先只注入自定义客户端的项目也会安装官方客户端。

### Fixed
- 修复 SDK 9 被识别为 8，以及精简安装缺少探活 HTTP 客户端的问题。探活与嗅探使用相同的 TLS 校验策略和 2 秒超时。
- 修复显式零重试被现代客户端默认值覆盖的问题，统一处理直接传入的布尔字符串。检查索引与验证查询的脚本同时接受 7.17 数组及 8.x / 9.x 响应对象。

## Unreleased — 2026-08-03（发布准备）

### Changed（破坏性）
- **最低要求提升到 PHP 8.2 与 Laravel 11**：`illuminate/*` 收敛为 `^11.0|^12.0`。原因是 PHP 8.1 只能搭配 `orchestra/testbench` 8.x → `laravel/framework ^10`，而 Laravel 10 已 EOL、全部版本被 Composer 安全公告拦截，CI 的 PHP 8.1 job 连依赖都装不上。与其保留一个装不上也测不了的兼容性声明，不如对齐仍在维护的版本线
- CI 单测矩阵改为 PHP 8.2 / 8.3 / 8.4

### Fixed
- README 与 `examples/USAGE.md` 的入门示例本身就是 `where()->orWhere()` 写法，会被新增的歧义守卫拦下；已改为正确写法并补上 OR 语义的说明

### Added
- `LICENSE`（MIT，与 `composer.json` 的声明对齐）
- `.gitattributes`：统一 LF 换行，并把 `tests/` `scripts/` `spec/` `examples/` `.github/` 等排除出 composer dist 包
- `composer.json` 补 `homepage` 与 `support`，指向 GitHub 仓库
- `composer.json` 补声明此前只靠 elasticsearch-php 传递带入的直接依赖：`php-http/discovery`、`psr/http-client`、`psr/http-message`（`src/Client/*` 直接 use 了它们的类）

## Unreleased — 2026-08-03（深度测试修复）

312 行真实数据（MySQL → ES）对账测试发现并修复：

### Fixed
- **`query_string` 转义挡不住裸的布尔关键字**：`escapeQueryString()` 此前只转义 Lucene 保留字符，`AND` / `OR` / `NOT` / `TO` 原样透传。实测用户输入 `NOT 任意词` 会命中全库（312/312）。现将大写布尔关键字降为小写使其退化为普通词项，修复后同一输入命中 0 条
- **非法条件不再被静默丢弃**：不支持的操作符、`between` 参数个数不对、`match_phrase` 用在不支持的字段类型、`dis_max` 传标量，此前只打一条 log warning 就把条件丢掉——实测 `where('status','nonsense',1)` 返回全部 312 行。现统一抛 `InvalidArgumentException`
- `where($f, 'dis_max', $v)` 的提前返回分支绕过了 `buildWhereCondition`，标量值会拼出非法 DSL；校验补到该分支上
- `where` / `whereNull` / `whereNotNull` / `whereNested` 的 bool 子句名做白名单校验，拼错（如 `shoud`）不再生成 ES 无法解析的 DSL

### Changed（破坏性）
- **`where()->orWhere()` 这类歧义写法改为抛异常**：must/filter 与 should 共存且未显式设 `minimum_should_match` 时，ES 会把 msm 默认成 0，should 只影响打分、完全不参与过滤。实测 `where('status',1)->orWhere('group','A')` 返回 161 行（等于只有 `status=1`），而 SQL 的 OR 是 236 行——静默少返回数据。现在构建期抛 `InvalidArgumentException` 并给出正确写法。顶层、`where()`/`orWhere()` 闭包、`whereNested()` 闭包都会检查
  - OR 语义：`->where(fn($q) => $q->orWhere(..)->orWhere(..))`
  - 仅作打分加权：显式 `->minimumShouldMatch(0)`
- **`paginate()` 越界页码对齐 Laravel**：此前 `$page = min($page, $maxPage)` 会把越界页钳制到最后一页，并把 `currentPage()` 谎报成最后一页（请求 page=99 拿到 page=7 的 12 条），客户端无限滚动因此永远翻不到底。现在返回空集且 `currentPage()` 如实反映请求值
- **`throw_exceptions=false` 不再吞掉调用方的构建期错误**：`paginate` / `count` / `aggregate` / `scrollPaginate` 的兜底处理此前会把 `InvalidArgumentException` 包成 `RuntimeException`，并在降级模式下静默返回 0 / 空集。该配置只应覆盖运行时故障，构建期错误现在一律原样上抛

### Added
- `tests/Integration/DeepQueryBuilderTest.php`：312 行数据的深度对账套件，覆盖操作符矩阵、布尔组合、四种分页、缓存切片、聚合去重、结果整形、索引切换与错误路径，关键结论与 SQL `COUNT(*)` 逐条对账
- README 新增「OR 查询的正确写法」章节

## Unreleased — 2026-08-03（上线前加固）

### Fixed
- `not like` 与 `like` 现在打在同一字段：text 存在 keyword 子字段时两者都走 `.keyword`。此前 `not like` 落在 analyzed text 上，wildcard 几乎不命中，等于排除不掉任何文档，且与 `like` 不互补
- `paginate()` 不再无条件写入 `es_last_sort_*` 缓存键。该键全库无人读取，此前即使 `cache_enabled=false` 也会以 3600s TTL 写入，键名含 DSL 摘要 + 页码，线上会持续膨胀；同时去掉重复的 `getLastSortValue()` 调用
- `SniffingNodePool` 在合并前对每个嗅探到的 `publish_address` 做带超时的 `HEAD /` 探测，不可达地址不再进入节点池。此前容器内网 / k8s Pod IP / NAT 后地址会被直接并入，RoundRobin 轮到即打进黑洞直到 curl 超时（实测单次阻塞 21s 并耗尽 `retries`）；探测结果按 `max(60, sniff_interval*5)` 秒缓存
- `PsrHttpClientFactory::make()` 支持超时参数；嗅探与探活客户端统一设为 2s 上限，不可达地址不再阻塞 `nextNode()`
- `whereArray()` 的三元组判定要求列表形态，`['query'=>..,'operator'=>..,'boost'=>..]` 这类三键选项数组不再被误判；三元组格式非法时跳过并告警，不再回落成「把整个数组当值」

### Changed
- **破坏性**：除 `in` / `not in` / `between` / `not between`（以及 date 等 range 型字段 `=` 的两元组）外，操作符收到列表值时抛 `InvalidArgumentException`。此前 `whereArray(['f' => ['a','b']])` 会拼出 `{"match":{"f":["a","b"]}}` 交给 ES 报错；改为构建期失败，且不采用「丢弃条件」方案——静默丢条件会放宽结果集，比报错更危险
- README 的 `ES_SNIFF_INTERVAL` 推荐值由 `60` 改为 `0`，并补充软嗅探的适用条件与容器化部署的风险说明

### Added
- `tests/Unit/ReleaseHardeningTest.php`：覆盖上述修复，并补齐此前零覆盖的 `addScriptField` / `checkESHealth` / `getHealth` / `autoPaginate` / `scrollPaginate` / `clearScroll` / `whereArray`
- `tests/Unit/SniffingNodePoolTest.php` + `tests/Support/FakePsrHttpClient.php`：不依赖真实集群即可验证嗅探地址的可达性过滤、探测缓存与嗅探失败回退

## Unreleased — 2026-08-02（深度审查修复）

### Fixed
- `processResults` 显式写入 `_id` / `_sort`，`_source` 中的同名字段（尤其 `sort`）不再遮蔽 ES 元数据；`getLastSortValue` 与 `SearchAfterIterator` 优先读 `_sort`
- full-result 缓存只在响应确实覆盖整个结果集时写入，避免其它分页本地切片缺行；`retryGetCache` 补上 full key 读取顺序
- `clearIndexCache()` 改为递增索引级缓存版本号（缓存键含该版本），不再依赖 store 的 tags 支持
- nested 闭包内 `whereNull` / `whereNotNull` 应用 `fieldPrefix`，不再查错字段
- `switchIndex` / `useAlias` / `from` 切换索引后重新加载 mapping
- `where($field, 'query_string', $string)` 默认转义保留字符（数组形态仍由调用方决定）
- `find($id, 'field')` 不再把 `$id` 混入 `_source`
- `count($field)` 改用 `value_count` 并读取 `value`；`aggregate()` 返回指标聚合体，且 `count()` 用完还原聚合状态
- 超过 `max_result_window` 的深分页不再静默回落到第 1 页（抛异常或降级并告警）
- `scrollPaginate` 使用默认 session 存储时校验页码连续，禁止「跳页却返回下一批」
- `SearchAfterIterator::rewind()` 清除构建器上的 `search_after`；取数失败改为抛异常而非当作取完
- `log_queries` / `throw_exceptions` / `cache_enabled` / `force_minimum_should_match` 统一 `filter_var` 归一，`.env` 的 `false` 生效
- `lock_ttl_factor` 配置真正参与锁 TTL 计算
- 节点探活 / 软嗅探复用主客户端的 `ssl_verification`（新增 `PsrHttpClientFactory`）
- `lock_ttl_factor` 配置真正参与锁 TTL 计算
- `hits` 缺少 `_source`（关闭 source / 只取 script_fields）不再报错

### Changed
- `elasticsearch.prefix` 真正生效：ServiceProvider 解析 `default_index` 时自动前置（已带前缀不重复拼接）
- `cache_ttl` 成为 default 策略基准（复杂查询 = 基准，简单查询 = 6 倍；默认 300 → 300/1800）
- `skip_bootstrap` / `like_prefers_keyword_subfield` 进入已发布配置
- `like` / `wildcard` 在 text 且存在 keyword 子字段时改打子字段（可用 `like_prefers_keyword_subfield=false` 关闭）
- msm 归一改为纯函数，不再写回 `dsl`；`toSql()` 仍展示实际下发的 DSL
- DSL 调试日志走 `dslLogger()`：宿主未配置 `esdsl` 通道时回退默认通道，日志异常不影响查询
- `phpunit.xml` 的 `ES_INTEGRATION` 默认改为 `0`（与文档一致，按需在 `.env.testing` 打开）
- `composer test:e2e` 追加 `scripts/e2e-examples-check.php`，覆盖 `ProductDocument::fromMysql`（含 `group_key` → `group`）与全部 `QueryRecipes`

### Added
- `clearSearchAfter()`；`examples/daily-reindex-alias-switch.md` 与 `examples/reindex/` 宿主日更重建骨架
- `tests/Unit/RegressionFixesTest.php` 覆盖上述修复，含 E2E index body 与 `examples/es/index-mapping.json` 的漂移守卫
- `.github/workflows/ci.yml`：PHP 8.1/8.2/8.3 单测矩阵 + ES 7.17 / 8.15 服务容器（含 MySQL）跑集成与 E2E

### Removed
- 未被调用的 `normalizeParams()` / `estimateResultSize()`

## Earlier — 2026-08-02

### Added
- Composer 包 `lowell/laravel-es-query-builder`（PSR-4 / ServiceProvider / 配置发布）
- `EsClientInterface` + elasticsearch-php 7.x / 8.x 双适配
- `force_minimum_should_match`（默认 true）：仅 should 查询 msm=0 时强制为 1
- `EsQueryString` 转义工具；Unit + Docker ES Integration 测试
- `spec/global/` 扩展全局约束
- 集群节点池：`ES_NODE_RESURRECT` 探活、`retries` 默认=节点数、`ES_SNIFF_INTERVAL`（8.x 软嗅探）/ `ES_SNIFF_ON_START`（7.x）

### Fixed
- `orWhere` 两参数条件静默丢失
- 新增 `orWhereNull`；`whereNull`/`whereNotNull` 支持 boolean
- 缓存击穿重试耗尽后回源；full-result 缓存可读
- SearchAfterIterator 默认 page size；`search_after` 要求 size>0
- `count()` + `collapse` 改走 search + cardinality
- 子查询 `newSubBuilder()` + mapping 进程内缓存
- `EsUtil` 语种判断 / 中文 MIXED 字段选择
- `.keyword` multi-field mapping 解析
- 版本检查改为可选 `expected_version`

### Removed
- `get1()` / `whereNested1()` / `buildNestedCondition()`
