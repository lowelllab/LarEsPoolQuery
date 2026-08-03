# Feature: 20260802_F001 - composer-package-hardening

## 需求背景

原 Laravel 项目内 ES 查询封装（`EsQueryBuilderIntegrated` 等）以零散文件形式存在，存在正确性缺陷、构造期性能问题，且未形成可复用的 Composer 包。需先独立成包，再系统性修复缺陷并建立单元 + 真实 ES 集成测试，最后验收归档。

**已确认决策：**
- 包名：`lowell/laravel-es-query-builder`，命名空间 `Lowell\EsQueryBuilder`
- 客户端：7.x / 8.x 双适配（`EsClientInterface` + Factory）
- `ProductModel`：移至 `examples/`，不参与 autoload/测试
- 测试：PHPUnit + Orchestra Testbench；Unit mock DSL + Integration 真实 ES
- 集成 ES：Docker `gsproject-elasticsearch`，端口 `9200`，账号 `elastic`；密码仅存 `.env.testing`（gitignore）
- 本地实测集群版本：`8.12.2`

**打包阶段已完成（本设计执行前基线）：**
- `composer.json` / PSR-4 / ServiceProvider / config
- 源码迁入 `src/`，示例迁入 `examples/`
- `EsClientInterface` + `Elasticsearch7Adapter` / `Elasticsearch8Adapter` / `EsClientFactory`
- 构造参数改为适配器；异常捕获改为 `Throwable`
- 增加 `skip_bootstrap` 配置项（供测试/后续子查询复用）
- 冒烟 Unit / Integration 测试通过；`composer install` 成功

## 目标

- 将包内已知正确性/性能缺陷修复到可发布状态
- 用 Unit（FakeEsClient 断言 DSL）覆盖核心构建逻辑
- 用 Integration（真实 ES 8.12 @9200）覆盖连通、索引 CRUD、基础查询与分页
- 验收通过后归档本 feature

## 方案设计

### 1. 包架构（已落地）

```
src/
  EsQueryBuilderIntegrated.php
  Contracts/EsClientInterface.php
  Client/{EsClientFactory,Elasticsearch7Adapter,Elasticsearch8Adapter}.php
  Util/EsUtil.php
  Iterators/SearchAfterIterator.php
  Providers/EsQueryBuilderServiceProvider.php
config/{elasticsearch.php,es-fields.php}
examples/{ProductModel.php,ES使用.md,README.md}
tests/{Unit,Integration,Support}
```

宿主安装：`composer require lowell/laravel-es-query-builder` + 二选一安装 `elasticsearch/elasticsearch` ^7.17 或 ^8.0。

### 2. 双客户端适配

- 运行时通过 `class_exists` 检测 8.x / 7.x ClientBuilder
- 8.x Response 统一 `asArray()` 归一
- Builder 只依赖 `EsClientInterface`，禁止再直接依赖 `Elasticsearch\Client` / `Elastic\Elasticsearch\Client`

### 3. 缺陷修复范围（待执行，需确认后动手）

按优先级：

| ID | 问题 | 修复策略 |
|----|------|----------|
| B1 | `orWhere` 两参数被当成三参数，条件静默丢失 | 在 `orWhere` 内用 `func_num_args()` 规范化后再转发 |
| B2 | `orWhereNull` 不存在；`whereNull` 不接受 boolean | 新增 `orWhereNull`；`whereNull`/`whereNotNull` 增加 `$boolean` |
| B3 | 仅 should + `minimum_should_match=0` 匹配全库 | 文档化语义；提供 `whereShouldGroup` 或修复示例用法；Builder 在「根 bool 仅 should 且 msm=0」时默认提升为 1（可配置） |
| B4 | 缓存重试耗尽返回空集合 | 改为回源执行一次 ES 查询 |
| B5 | `get()` 完整结果缓存键写/读不一致 | 读路径同时检查 full key，或统一只写 page key |
| B6 | SearchAfterIterator 未设 size 导致死循环 | 构造时默认 `take(100)`；`limit<=0` 时拒绝 search_after |
| B7 | `count()` + `distinct/collapse` 走 `_count` 带 aggs 400 | 与 `paginate` 对齐：collapse 时用 search size=0 + cardinality |
| B8 | 构造函数/闭包子查询重复 info+mapping | 进程内按 index 缓存 mapping；子 builder 强制 `skip_bootstrap` 并继承 mapping/analyzers |
| B9 | `EsUtil::isEnglish/isNumber` 错误解构 | 改为关联数组读取 `type` |
| B10 | `getKeyField` 中文 MIXED 误指 `name_en` | 改为 `name_cn` |
| B11 | `query_string` / wildcard 未转义 | 增加保留字符转义工具，单字符搜索改用安全 API 或转义后 query_string |
| B12 | 版本检查写死 8.15.0 | 改为配置 `expected_version`（可空=仅记录实际版本，不告警 mismatch） |
| B13 | `clearIndexCache` 的 tags 检测无效 | 改用 Cache store 能力检测或文档标明需 Redis tags |
| B14 | `.keyword` mapping 解析失败 | `getFieldMapping` 支持 `fields` 子字段 |
| B15 | `paginate` 缓存命中日志位置错误；未定义 `$pageSize` | 修正日志与死代码 |
| B16 | 删除死代码 `get1`/`whereNested1` | **已确认：直接删除**（含仅被其调用且不再使用的附属逻辑，若有） |

**已确认补充：**
- B3：同意默认强制 `minimum_should_match=1`（可配置关闭）
- 全局约束：已初始化 `spec/global/`，后续 Task 执行前读取 `constraints.md` 并在归档前回写完善

**明确不做（YAGNI）：**
- 不把 `examples/ProductModel` 修成可运行 Eloquent Model
- 不实现完整 7.x 集群集成测试矩阵（Unit 覆盖 7 adapter 契约即可；Integration 以本机 8.12 为准）
- 不引入 Pest
- 本迭代不强制生成全局配图（可后续补）

### 4. 测试策略

**Unit（FakeEsClient）：**
- where / orWhere / whereIn / nested / orderBy 生成的 DSL 结构断言
- B1/B2/B4/B5/B6/B7/B9/B10/B14 回归用例
- 缓存锁重试回源（Mock Cache facade）

**Integration（真实 ES）：**
- 连通性（已有）
- 创建临时索引 `lowell_esqb_test_*`，写入样例文档，验证 term/match/paginate/search_after/count+collapse
- tearDown 删除临时索引
- 无 `.env.testing` 或 `ES_INTEGRATION=0` 时 skip

### 5. 安全与密钥

- 密码仅存在本地 `.env.testing`（已 gitignore）
- 仓库仅保留 `.env.testing.example`
- 集成测试与 `scripts/probe-es.php` 只从环境变量读取

## 实现要点

- 子查询创建统一走内部工厂方法 `newSubBuilder()`，继承 client/index/config/mapping，并 `skip_bootstrap=true`
- mapping 缓存可用静态数组 `private static $mappingCache = []`，键为 index 名
- B3 默认行为变更需在 README 与 CHANGELOG 注明（breaking-ish：修复错误语义）

## 验收标准

- [ ] `composer test:unit` 全部通过
- [ ] `composer test:integration` 在本地 Docker ES 上全部通过
- [ ] 上表 B1–B15 均有对应修复或明确推迟说明
- [ ] 包可被 `composer install` 安装，README 示例与真实 API 一致
- [ ] 无密钥进入版本库（`.env.testing` 不被跟踪）
- [ ] feature 归档完成

## 约束一致性

当前仓库无 `spec/global/`，本特征为包初始化，不涉及宿主全局架构约束。
