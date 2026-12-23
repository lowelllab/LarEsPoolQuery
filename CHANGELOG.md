# Changelog

## [2.2.0] — 2026-12-23

**升级提示**　使用脚本字段的应用请先检查滚动升级期间的缓存隔离。自定义客户端需保留写入状态、精确总数和完整排序值。详见[升级与回滚指南](UPGRADE.md)和[发布说明](docs/releases/v2.2.0.md)。

### 分发、长期维护与生产验证

- 默认通过 Packagist 安装，正式版本增加独立的公共源同步和实际 dist 校验。Laravel 12、13 的升级与回滚测试均纳入 v2.1.0，并验证 v2.1.0 与 v2.2.0 共享 Redis 和 FileStore。
- 统一单条和批量写入效果判断。单条返回的操作结果与请求冲突、明确超时或包含错误时，管理器失效缓存并抛出异常，避免误报成功。
- 扩大 PHPStan 5 级覆盖范围。三节点 TLS 演练新增副本不可用、严格写入和逐节点恢复核对。CI 保存性能原始样本，并在环境和样本规模一致时比较变化。

### 字段别名、LIKE 空白与 DSL 计量

- 按物理索引解析 Mapping 字段别名，修复等值、短语及通配符查询的字段推断。跨来源无法统一选择真实子字段时明确报错。
- 新增 `like_preserve_whitespace`，默认沿用原有的首尾空白处理。开启后按原模式匹配，仍拒绝空白模式。
- 紧凑预览、复杂度阈值与请求事件按默认 SDK 的 JSON 浮点数规则计量。补充布尔分组扩展示例及嵌套过滤的命中、阈值和计分回归。

### 分页、游标续读与导出一致性

- 普通分页在计数和搜索范围相同时从一次搜索取得精确总数与记录。分组及自定义计数保留原路径。自动分页使用当前缓存版本的首页总数，切换 Scroll 时另开快照。
- 固定游标排序值，核对续读边界和缓存页元数据。拒绝无法无损编码的游标、下界总数和不完整的分页响应。自定义客户端请保留精确的 `hits.total`。
- PIT 检查复合排序中的 `_shard_doc`、相邻页重复和严格模式总数变化，兼容显式分片排序不在末尾时的附加列。Scroll 拒绝空字符串或类型错误的文档 ID，以及显式返回无效 relation 的总数。
- Redis 与 FileStore 的版本批读只为涉及的待补偿键单独恢复，其他热键继续批读。

### 动态映射、查询依赖与脚本字段

- 使用共享 Redis 或 FileStore 时，物理索引和读别名可按写入版本识别已有文档动态新增的字段。多索引别名也会重新检查原先缺少该字段的来源，避免忽略新的类型冲突。
- 修复原生 Laravel Collection 包裹的查询漏记外部名单依赖、跳过布尔校验和低估候选值数量的问题。自定义查询容器请先转换为数组、普通 `stdClass` 或原生 `Collection`。
- 查询、分页、全集缓存和默认 Scroll 会话按构建器显式声明的脚本字段名隔离。升级后，涉及额外返回字段的默认 Scroll 会话需重新开始。

### Bulk 写入与缓存一致性

- 批量输入逐条固定文档值，修复生成器复用对象或 PHP 引用时同一批次的前序文档被改写的问题。默认正文仍为数组，自定义客户端应按 JSON 值处理内嵌对象。
- 对效果未知的子项核对物理索引与别名，覆盖删除和严格物理索引模式。缺失目标或元数据不可用时轮换共享缓存版本。明确的 409 冲突不触发失效。
- 显式超时的子项计入失败位置，顶层超时中止后续批次。写入事件按项汇总失败分片，保留已生效操作数，对副本异常或结果未知的写入不再报告确认成功。

## [2.1.0] — 2026-12-22

**升级提示**　结果缓存键升至第 9 版。请检查自定义字段投影、游标起点、子类同名方法及索引元数据权限，详见[升级与回滚指南](UPGRADE.md)和[发布说明](docs/releases/v2.1.0.md)。

### 缓存与分发

- 单机 Redis 分批读取别名依赖版本，FileStore 合并仓库调用。显式关闭完整结果缓存时不再读取其他查询预热的完整结果。
- 增加别名缓存基准和跨进程依赖切换回归。正式版 ZIP 同时验证从 v1.0.0、v2.0.0 升级与回滚，新增可单独运行的 Packagist 安装核验脚本。

### 查询校验与写入

- 原生 `knn.filter` 的单个过滤条件和列表参与布尔语义校验与查询复杂度统计，向量坐标不占用 `terms` 候选预算。
- 单文档和 Bulk 支持 `include_write_effects`，按生效动作、各类 `noop`、冲突、分片失败和未知效果计数。请求事件提供相同统计，原有成功计数和写入确认规则不变。
- Bulk 支持可选的 `max_bytes`，按未压缩 NDJSON 字节和操作数共同切批。启用扩展后可按原始输入位置定位失败项，单条超限会在提交该批前中止。

### 分页与导出

- 修复 `SearchAfterIterator` 及 `rewind()` 丢失起始断点、读取失败后仍暴露旧页的问题。自动分页仅在首页选型，普通续页不再误接旧 Scroll。
- 新增 `withIndexMetadata()` 和 `findUnique()`，用于区分不同物理索引的同 ID 文档并显式检查唯一性。默认输出格式与 `find()` 保持兼容。
- 严格 PIT 增加单独按 `_shard_doc` 排序时的页内与跨页顺序校验。SQL 遍历遇到连续 32 个带游标空页时中止并释放游标。

### 别名与 Mapping

- 修复自动建索引后模板读别名仍命中旧结果的问题，覆盖单条写入、Bulk、upsert 和文档被拒绝后已建好的空索引。
- `putMapping()` 和 `putSettings()` 复核物理索引身份与前后绑定，补齐并发新增别名的缓存失效。新增 Redis 与 FileStore 跨进程回归。
- 修复关闭结果缓存后共享 Mapping 版本逐出、禁用 Mapping 复用后 `newQuery()` 沿用旧映射的问题。字段推断按当前索引或别名读取 `es-fields` 后备配置。

### 字段隔离与索引管理

- 合并宿主与 `select()` 的字段限制，保留排除项与关闭状态，修复布尔字面字段和含逗号字段在搜索、按 ID 读取与 PIT 中表现不同的问题。第 9 版结果键隔离旧缓存。
- 顶层 `q` 与 `body.query` 同时出现时抛出 `InvalidArgumentException`，避免列表、聚合与计数采用不同条件。
- 索引配置更新和删除通过 `getIndex()` 核对物理索引身份，拒绝别名和数据流，与严格 Bulk 共用校验。详见[升级指南](UPGRADE.md)。

## [2.0.0] — 2026-12-22

- **升级前请检查子类**。两个构建器的 `pitIterator()` 和 `clearIndexCacheIn()` 新增可选尾参。旧子类覆盖签名需同步调整，详见[升级指南](UPGRADE.md)。
- 增加[正式版 ZIP 构建和分发验证](docs/releases/v2.0.0.md)，核对标签、API 差异、Composer 来源、Laravel 12 升级与回滚及 Laravel 13 新装。

- SDK 8/9 定期嗅探限制探测缓存、每轮地址数量和耗时，淘汰已离开拓扑的地址。Scroll 分页独立保存请求投影，避免并发 Fiber 串用字段别名。
- 请求事件新增 `transport_outcome` 和 `write_confirmed`，按管理器的确认条件识别分片未就绪、Bulk 缺项和响应不完整，保留写入防重放策略。
- 结果缓存可选按行数和字节限制写入，超限仍返回完整结果。新增大小、读取耗时和超限原因，补充真实 Redis、ArrayStore 及大规模 DSL 构建性能基线。

- `pitIterator()` 和 `PointInTime::iterate()` 可选 `strict: true`。打开快照前拒绝外部名单、相对时间及不可核验的动态条件，按第一页精确总数逐页检查命中，最后一页满页时省去空页请求。
- 新增默认关闭的 `merge_nested_terms`。只将无评分、同一路径和固定条件的单字段候选 OR 合并为一个 nested 中的 terms。增加 10 到 1,000 个候选的真实集群对照、跨子对象反例与评分验证。

- 按条件更新、删除和显式刷新会在请求前后记录别名绑定，合并失效新旧物理索引和读别名。建索引后识别模板添加的别名，无法确认绑定或检测到并发切换时轮换共享缓存版本。
- Laravel 默认缓存仓库解析失败时按客户端记录补偿目标并通知宿主，恢复后先更新版本再读缓存。新增真实 ES 与多进程 Redis、FileStore 回归。
- 显式空列列表会在读取前抛出 `InvalidArgumentException`，保留原投影。Fiber 中的普通读取按发起时的字段别名与脚本字段处理响应。
- 修复首次跨进程 Mapping 更新后旧构建器可能使用过期字段规则的问题。内置适配器校验 Mapping 响应状态和结构，严格模式下切换失败保留原索引。
- 枚举条件按实际标量编译，修复相对日期枚举错误命中缓存的问题。直接调用 PIT 和向量搜索也会递归检查混合布尔分组的 `minimum_should_match`。
- 增加 Illuminate 13、Testbench 11 和 PHPUnit 12 支持，保留 PHP 8.2 与 Illuminate 11、12 的运行约束。扩展 PHP 8.5 与三代 Elasticsearch 的 CI 覆盖。
- 第 8 版结果缓存以数组保存集合和分页状态，兼容 Laravel 13 禁止反序列化类的缓存配置。自定义集合及含对象、资源或引用的结果跳过写入，旧键按 TTL 到期。
- 新增独立 Laravel 宿主及 GitHub 标签安装检查，覆盖服务发现、配置缓存、真实读写和缓存失效。新增可选百万文档 PIT 遍历，逐条核对 ID 与排序值。
- 服务端信息与 Mapping 按客户端和作用域使用有容量上限的 LRU 缓存，支持独立 TTL 和 `QueryBuilder::metadataCacheStats()`。过期、主动失效与并发慢请求不会重新发布先前的条目。
- 可选 `ES_DSL_METRICS` 为搜索和计数请求增加嵌套规模指标，复杂度超限时报告告警或拦截。
- 增加元数据容量和真实 Laravel Redis 队列回归。三节点 TLS 演练使用同一客户端验证停机、读重试、节点重新加入和文档 ID。
- 游标分页和 `SearchAfterIterator` 按原始命中续查，按处理后可见行填页。新增每页搜索次数上限。PIT 跳过被过滤的记录，`take()` 只计算交付行。
- 折叠计数包含缺失组，页码分页根据实际预读判断是否有后页。分组游标提前校验排序字段。
- SDK 7 工厂和 SDK 8、9 适配器保留超出 PHP 整数范围的 JSON 整数。第 7 版结果缓存隔离旧排序值，并保存分页边界与预读状态。
- 修复 `should` 和 `must_not` 共存时追加过滤可能扩大命中范围的问题。校验子类最终生成的查询与后置过滤条件。
- 提前拒绝空范围边界、无效匹配值、冲突的并发更新参数和字段别名。支持在查询、分页、PIT 和 `find()` 中投影对象及对象数组的点路径。
- 严格模式切换索引失败时保留原查询。降级模式可在目标恢复后重试加载 Mapping，无法确认来源时绕过结果缓存。
- 结果缓存跟踪最终查询及分页计数中的外部 `terms lookup` 和物理来源，动态目标、相对日期及无法可靠追踪的查询绕过缓存。
- 索引、映射与别名管理共享元数据版本，常驻进程能重新解析已变更的别名。已编译的字段条件仍需重新构造。
- 文档与批量管理器新增 `searchable` 写入可见性策略。默认 `eventual` 保留原刷新行为。
- 缓存失效失败会尝试淘汰版本并发送观测事件，提供持久化补偿回调和独立重试接口。新增 ES、Redis 跨进程回归测试。

## [1.0.0] — 2026-12-21

首个稳定版。`lowell/laravel-es-query-builder` 通过同一套 PHP 接口支持 Elasticsearch 7.17、8.x 和 9.x。以下内容汇总首版发布前的开发记录。使用过开发分支的应用请先阅读[升级指南](UPGRADE.md)。

### 新增

- 提供 `Lowell\EsQueryBuilder\Query\QueryBuilder`，保留 `EsQueryBuilderIntegrated` 兼容入口。支持 Laravel 容器解析，也可仅安装 Illuminate 生产组件，显式注入客户端、缓存仓库与 `PaginationContext`。
- 由 `EsClientFactory` 根据实际安装的官方 SDK 选择 7、8 或 9 适配器。应用可通过 `CapabilitiesInterface` 判断 PIT、SQL、向量检索、ES|QL、语义检索与 `FORK` 能力。语义检索需配置推理端点并显式开启。
- 支持 `whereNestedIn()`、`whereAttributes()`、`toDslJson()`、`queryStats()` 和 `optimizeDsl()`。默认精简冗余过滤，精确 OR 合并需显式开启。可对深度、嵌套数、叶子数、字节数以及单个和全部 `terms` 的候选数设置告警或拦截。
- 支持普通页码、免总数 `simplePaginate()`、单向 `cursorPaginate()`、Scroll 和 `pitIterator()` 快照遍历。游标分页和 `SearchAfterIterator` 会检查跨页排序边界。
- 新增 `DocumentManager`、`BulkManager`、`IndexManager` 和 `AliasManager`。支持乐观并发控制、按条件写入、逐项处理批量结果、流式分批、物理索引校验、映射与设置更新及别名切换。
- 工厂客户端支持连接、单次请求、总预算和探测超时，默认分别为 2、30、60、2 秒。可选 `TelemetryObserver` 与 PSR-3 日志提供重试、故障、慢请求、缓存等待和 Bulk 逐项分类。
- 提供真实集群集成测试、MySQL 端到端对账、Redis 多进程竞争、最低生产依赖检查和查询基准。新增独立消费项目、Laravel 常驻进程模拟和三节点 TLS 验证，脚本见[源码仓库](https://github.com/lowelllab/LarEsPoolQuery/tree/v1.0.0/scripts)。

### 兼容性变化

- 最低环境为 PHP 8.2 和 Illuminate 11，支持 Illuminate 12。官方 `elasticsearch/elasticsearch` 与 Guzzle 7 为运行依赖。每份应用安装选择一个与集群匹配的 SDK。使用 7.17 的应用需将 `ezimuel/ringphp` 更新至至少 1.2.2。
- 非法操作符、空候选列表、无效区间、歧义布尔组合和依赖冲突映射的自动推断会抛出 `InvalidArgumentException`。`throw_exceptions=false` 仅适用于可降级的运行时故障。
- `text` 字段的 `!=` 和 `<>` 否定与等号相同的 `match` 条件。显式 `match` 默认使用搜索分析器。`like` 和 `not like` 优先使用已有的 `keyword` 子字段。字符串 `query_string` 默认处理保留符号和大写布尔关键字。
- `find()` 在无过滤且确认物理索引等条件下保留实时 GET。带过滤、别名或未解析目标时使用按 ID 搜索，写后可见性取决于刷新。脚本返回值保存在 `_fields`，保留 ES 的数组形态。
- 页码链接限定在可读窗口内。超出实际末页时保留原页码，超出 `max_result_window` 默认抛错。旧版 Scroll 会话需重新开始，后续使用 `scroll_token` 续页。
- 普通查询和分页共用缓存策略。第 5 版缓存键包含有效 TTL、最终请求、连接与权限作用域和数据版本，旧条目按原 TTL 过期。覆盖 `processResults()` 的子类默认绕过结果缓存。工厂客户端默认复用服务端信息 30 秒。
- 内置适配器禁止写入、创建及推进 Scroll、打开 PIT 和 SQL 提交与翻页的自动重放。按条件写入遇到可识别的部分失败会抛出 `ByQueryException`，保留进度。`ES_LOG_QUERIES` 只记录结构摘要。

### 修复

- 修复两参数 `orWhere()` 丢失条件、`whereArray()` 误读候选列表、嵌套字段前缀重复及多索引映射依赖返回顺序的问题。
- 修复按 ID 读取绕过过滤或字段裁剪的问题。`newQuery()` 和默认闭包保留子类上下文。`first()`、临时投影、分页、计数和聚合独立执行，避免覆盖后续查询状态。
- 修复字段计数、折叠计数、同名聚合和 `post_filter` 的统计范围。`count($field)` 使用 `value_count`，折叠总数使用 `cardinality` 估算。
- 修复游标重复读取首页、越界反复返回末页、缓存切片缺行、失锁后覆盖新结果和单独淘汰版本键后读回旧数据的问题。并发 Fiber 读取隔离路由、投影和缓存快照。
- 修复 SDK 9 识别、零重试配置、不可达嗅探地址加入节点池、节点耗尽分类和 HTTP 200 的批量删除缺失项误报成功等问题。

### 移除

- 移除开发期的 `get1()`、`whereNested1()`、`buildNestedCondition()`、`normalizeParams()` 和 `estimateResultSize()`。读取和嵌套条件改用 `get()` 与 `whereNested()`。

[首版前的完整开发记录](https://github.com/lowelllab/LarEsPoolQuery/blob/23fdc182b80eca147139e81ac2f631792a108b94/CHANGELOG.md)包含 2026 年 8 月至 12 月的逐次变更、复现与修复过程。

[2.2.0]: https://github.com/lowelllab/LarEsPoolQuery/releases/tag/v2.2.0
[2.1.0]: https://github.com/lowelllab/LarEsPoolQuery/releases/tag/v2.1.0
[2.0.0]: https://github.com/lowelllab/LarEsPoolQuery/releases/tag/v2.0.0
[1.0.0]: https://github.com/lowelllab/LarEsPoolQuery/releases/tag/v1.0.0
