# 项目架构约束

> 本文件为 `lowell/laravel-es-query-builder` 扩展的硬约束。后续 feature 执行前必须读取；若实现偏离，须在该 feature 的 design 中显式标注理由，并回写完善本文件。

## 技术栈
- **语言:** PHP ^8.1（本地开发/CI 以 8.2 为准）
- **框架集成:** Laravel illuminate 组件 ^9|^10|^11|^12（Cache / Pagination / Support）；通过 Orchestra Testbench 做包级测试
- **搜索引擎:** Elasticsearch 服务端 7.17+ / 8.x；本仓库集成测试默认对接 Docker ES 8.12@9200
- **ES 客户端:** `elasticsearch/elasticsearch` ^7.17 **或** ^8.0（二选一安装）；包代码只依赖 `Lowell\EsQueryBuilder\Contracts\EsClientInterface`
- **测试:** PHPUnit ^10|^11 + Orchestra Testbench；Unit（FakeEsClient）+ Integration（真实 ES）
- **包管理器:** Composer 2.x
- **前端框架:** （未检测到 — 本包为后端库）
- **数据库:** （未检测到 — 本包不直接访问 SQL）

## 架构决策
- **目录结构:**
  - `src/` — 唯一 PSR-4 源码根（`Lowell\EsQueryBuilder\`）
  - `config/` — 可 publish 的 Laravel 配置
  - `examples/` — 宿主业务示例，**禁止**加入 autoload / 包测试
  - `tests/Unit` — Mock DSL 断言；`tests/Integration` — 真实 ES
  - `spec/` — SDD 设计/计划/全局知识
- **分层架构:**
  - 查询构建器 → `EsClientInterface` → Adapter(7/8) → 官方客户端
  - 禁止 `EsQueryBuilderIntegrated` 直接依赖 `Elasticsearch\Client` 或 `Elastic\Elasticsearch\Client`
- **客户端归一:** Adapter 必须将响应归一为 `array`（8.x `asArray()`）
- **子查询:** 闭包/`whereNested` 必须通过 `newSubBuilder()` 创建，继承 mapping，且 `skip_bootstrap=true`，禁止每个闭包重新 `info`+`getMapping`
- **Mapping:** 按 index 名做进程内静态缓存；测试可 `clearMappingCache()`
- **集群节点池:**
  - `retries` 未配置时必须默认 `max(count(hosts), 1)`，保证跨节点故障切换
  - `node_pool.resurrect` 默认 true；探活须支持 Basic Auth（`BasicAuthElasticsearchResurrect`）
  - ES 8.x 无原生 sniffing：用 `SniffingNodePool` + `sniff_interval` 软嗅探 `/_nodes/http`
  - 嗅探到的 `publish_address` 必须先探活再并入节点池：该地址是集群自视角（容器内网 / Pod IP / NAT 后），对客户端未必可路由；未经探测就合并会让 RoundRobin 把请求打进黑洞
  - 探活 / 嗅探的 HTTP 客户端必须设超时上限，禁止使用无超时客户端阻塞 `nextNode()`
  - `sniff_interval` 默认 0（关闭）；仅在应用与 ES 同网段且节点动态增减时才建议开启
  - ES 7.x 可用 `sniff_on_start` / `SniffingConnectionPool`

## API / DSL 风格
- 对外 API 对齐 Laravel Query Builder 习惯：`where` / `orWhere` / `when` / `orderBy` / `paginate` 等
- `orWhere($field, $value)` 两参数必须等价于 `orWhere($field, '=', $value)`，禁止静默丢条件
- bool 子句：`must` / `should` / `filter` / `must_not`；过滤类条件优先 `filter`（不计分）
- **仅 should 查询：** 当 must/filter/must_not 皆空且 `minimum_should_match` 缺失或为 0 时，默认强制为 `1`（配置 `force_minimum_should_match`，默认 true）
- `like` → wildcard 前必须转义用户输入中的 `*` `?` `\`；`query_string` 默认转义保留字符
- `like`/`not like`/`wildcard` 目标字段：text 且存在 keyword 子字段时改打子字段（`like_prefers_keyword_subfield=false` 可关闭）；`like` 与 `not like` 必须始终打同一字段，否则两者不互补
- 列表值（`['a','b']`）只允许用于 `in` / `not in` / `between` / `not between`，以及 range 型字段 `=` 的两元组；其余操作符必须抛 `InvalidArgumentException`，禁止丢弃条件（丢条件会放宽结果集）
- 构建期发现的非法条件（未知操作符、参数个数不对、bool 子句名拼错）一律抛 `InvalidArgumentException`；禁止「只打 warning 然后丢掉条件」
- must/filter 与 should 共存且未显式声明 `minimum_should_match` 时必须抛 `InvalidArgumentException`（顶层与各类闭包子 bool 同等对待）：ES 此时把 msm 默认成 0，should 只影响打分不参与过滤，`where()->orWhere()` 会静默少返回数据。OR 语义用只含 `orWhere` 的独立闭包表达，打分加权用显式 `minimumShouldMatch(0)` 表态
- `throw_exceptions` 只覆盖运行时故障；`InvalidArgumentException` 必须原样上抛，禁止包装成 `RuntimeException` 或在降级分支里返回 0 / 空集
- `paginate()` 越界页码返回空集并如实上报 `currentPage()`，禁止钳制到最后一页（会让客户端无限滚动翻不到底）
- `escapeQueryString()` 必须同时处理保留字符**和**裸布尔关键字（`AND`/`OR`/`NOT`/`TO`）：Lucene 只认大写形态，不处理时用户输入 `NOT x` 可命中全库
- 构建 DSL 的归一（如 msm）必须是纯函数，禁止写回 `$this->dsl`，否则缓存键会随调用次数漂移
- 不支持 SQL join/union/lock；调用时抛 `RuntimeException` 501

## 编码规范
- **命名空间:** `Lowell\EsQueryBuilder\...`；测试 `Lowell\EsQueryBuilder\Tests\...`
- **包名:** `lowell/laravel-es-query-builder`
- **异常:** 捕获 `Throwable`；对外可包装为 `RuntimeException`；禁止依赖 7.x 专用 `Elasticsearch\Common\Exceptions\*`
- **死代码:** 禁止保留并行实验方法；`get1`/`whereNested1` 已在 F001 删除，禁止重新引入并行副本 API
- **配置项:** `force_minimum_should_match`（默认 true）、`expected_version`（可空）、`skip_bootstrap`（子查询/测试）、`like_prefers_keyword_subfield`（默认 true）
- **日志:** DSL debug 日志受 `log_queries` 配置约束；禁止无开关地序列化完整 DSL
- **日志通道:** 统一走 `dslLogger()`；宿主未配置 `esdsl` 通道时回退默认通道，日志异常禁止冒泡影响查询
- **中文注释:** 允许；用户文档与 spec 使用中文

## 测试约束
- 每个修复 Task 必须带 Unit 回归用例
- Integration 依赖 `.env.testing`（gitignore）；无密码或 `ES_INTEGRATION=0` 时必须 skip，不得失败
- Integration 使用临时索引前缀 `lowell_esqb_test_`，用例结束必须删除
- 禁止把真实密码写入仓库文件（含 README、spec、测试源码）
- `phpunit.xml` 的 `ES_INTEGRATION` 默认为 `0`；打开集成测试靠 `.env.testing` 或外部环境变量
- 集成/E2E 用例必须同时兼容 7.x（响应为数组）与 8.x（响应对象带 `asArray()`）；8.x 专属特性（如软嗅探节点池）须显式 skip
- CI 必须同时覆盖 ES 7.17 与 8.x 两条客户端路径（`.github/workflows/ci.yml`）
- `examples/` 的可执行校验只能放在 `scripts/`（如 `e2e-examples-check.php`），不得进 PHPUnit 套件；`scripts/e2e-fixtures.php` 的 index body 与 `examples/es/index-mapping.json` 由单测守卫一致性

## 缓存约束
- 缓存键必须包含 index、index_cache_version、version、dsl、分页参数、select
- 缓存击穿：抢锁失败重试耗尽后必须**回源查询**，禁止返回空集合冒充无数据
- full-result 缓存的读写键必须一致；读取顺序：page key → full key（再本地切片），重试路径同样遵守
- 只有响应确实覆盖整个结果集（无 offset/search_after 且 hits ≥ total）才可写 full key
- `clearIndexCache()` 通过递增索引级缓存版本号实现，不得依赖 Cache store 的 tags 支持

## 结果整形约束
- `_source` 中的业务字段禁止遮蔽 ES 元数据；`_id` / `_sort` 必须显式赋值
- search_after 游标一律读 `_sort`（`sort` 仅作兼容回退）

## 配置归一约束
- 所有布尔配置项（含宿主直传）必须 `filter_var(..., FILTER_VALIDATE_BOOLEAN)` 归一，`.env` 的 `"false"` 必须生效
- 已发布的配置项必须真正生效（如 `lock_ttl_factor`、`prefix`、`cache_ttl`），否则删除该配置项
- `elasticsearch.prefix` 由 ServiceProvider 在解析 `default_index` 时前置，且不得对已带前缀的名字重复拼接
- 节点探活 / 软嗅探的 HTTP 客户端必须复用主客户端的 `ssl_verification`

## 分页约束
- `from/size` 遵守 `max_result_window`（默认 10000）；超限必须显式报错或告警降级，禁止静默改回第 1 页
- `scrollPaginate` 只支持顺序翻页；默认 session 存储下跳页必须抛异常
- 迭代器取数失败必须抛出，禁止用空集合冒充「取完了」
- `search_after` 必须已设置排序且 `size/limit > 0`；Iterator 默认 page size 100
- `count()` 遇到 `collapse` 时禁止走 `_count` API + aggs；改用 search size=0 + cardinality

## 部署 / 发布
- 库包：`composer.lock` 可不提交；应用宿主自行锁定客户端主版本
- 发布前：`composer test:unit` 必过；有 ES 环境时 `composer test:integration` 必过
- 配置发布 tag：`es-query-builder-config`

## 安全约束
- ES 账号密码仅来自环境变量 / `.env.testing`（本地）/ 宿主 `.env`
- 用户搜索输入不得未转义进入 `query_string` / leading-wildcard 滥用场景需在业务层限制
- 不在日志中输出明文密码

## 持续完善规则
- 每个已完成 feature 归档前，回顾本文件：新增/修正约束写入对应章节，并更新文末「最后更新」
- 发现实现与约束冲突时：先改代码满足约束，或经确认后改约束并注明变更原因

---
*最后更新: 2026-08-03 — 补充 like/not like 字段一致性、列表值拦截、嗅探地址探活与探活超时约束*
