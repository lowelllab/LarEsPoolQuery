# Composer 包硬化与缺陷修复 执行计划

**目标:** 在已完成的 Composer 包骨架上，修复查询构建器正确性/性能缺陷，补齐 Unit + 真实 ES Integration 测试并验收归档。

**技术栈:** PHP 8.2、Composer、PHPUnit 11、Orchestra Testbench 10、elasticsearch-php 8.x（dev）、Docker ES 8.12.2@9200

**设计文档:** `spec/feature_20260802_F001_composer-package-hardening/spec-design.md`

## 改动总览

- 核心改动集中在 `src/EsQueryBuilderIntegrated.php`（查询语义、缓存、分页、mapping、子 builder）与 `src/Util/EsUtil.php`；适配层已在打包阶段落地，本计划仅补契约测试。
- Task 1–2 修正确性与性能，Task 3 补测试，Task 4 文档/清理，最后 Acceptance；测试依赖 Task 1–2 的行为变更。
- 关键决策：子查询统一 `newSubBuilder()` + 静态 mapping 缓存；缓存击穿回源而非空结果；Integration 使用临时索引前缀 `lowell_esqb_test_`，密码只读 `.env.testing`。
- B16 已确认删除 `get1`/`whereNested1`；全局约束见 `spec/global/constraints.md`，每个 Task 开始前读取并遵守。

---

### Task 0: 环境准备

**背景:**
确认打包基线与工具链可用，避免后续修复被环境问题阻塞。

**执行步骤:**
- [x] 读取全局约束 `spec/global/constraints.md`，确认本计划无冲突
- [x] 确认 Docker ES 健康且可认证
  - `php scripts/probe-es.php`
  - 预期 JSON 含 `version.number`（当前 8.12.2）
- [x] 确认依赖与基线测试
  - `composer install`
  - `vendor/bin/phpunit --testsuite Unit`
  - `vendor/bin/phpunit --testsuite Integration`

**检查步骤:**
- [x] 单元冒烟通过
  - `vendor/bin/phpunit --testsuite Unit`
  - 预期: OK
- [x] 集成连通通过
  - `vendor/bin/phpunit --testsuite Integration`
  - 预期: OK（需 `.env.testing`）

---

### Task 1: 查询语义与 API 正确性修复

**背景:**
`orWhere` 两参数静默丢条件、`orWhereNull` 缺失、`minimum_should_match` 误用、EsUtil 语种判断错误等会导致生产返回错误数据。

**涉及文件:**
- 修改: `src/EsQueryBuilderIntegrated.php`
- 修改: `src/Util/EsUtil.php`
- 新建: `tests/Unit/WhereClauseTest.php`
- 新建: `tests/Unit/EsUtilTest.php`

**执行步骤:**
- [x] 修复 `orWhere()` 参数归一（B1）
  - 位置: `EsQueryBuilderIntegrated::orWhere()`
  - 非闭包时：若 `func_num_args()===2`，则 `$value=$operator; $operator='='`，再 `where($field,$operator,$value,'should')`
- [x] 扩展空值 API（B2）
  - `whereNull(string $field, string $boolean='must')`：按 `$boolean` 写入；`must` 时保持现有 must_not+exists；其它 boolean 按语义挂 exists/must_not
  - 新增 `orWhereNull(string $field)` → `whereNull($field,'should')` 的等价语义（should 内嵌 must_not exists，或文档约定）
  - 推荐实现：`whereNull` 始终生成 `['bool'=>['must_not'=>[['exists'=>['field'=>$field]]]]]` 并放入指定 `$boolean` 子句；`orWhereNull` 调用 `whereNull($field,'should')`
  - 同步 `whereNotNull($field,$boolean='must')`
- [x] 安全化仅-should 的 msm（B3）
  - 在 `buildParams()` 末尾：若 bool 仅有 should、must/filter/must_not 皆空、且 `minimum_should_match` 缺失或为 0，则设为 1（配置项 `force_minimum_should_match` 默认 true）
- [x] 修复 EsUtil（B9/B10）
  - `isEnglish`/`isNumber`：`$type = self::checkKeyString($str)['type'] ?? ''`
  - `getKeyField`：MIXED+中文分支改为 `$field='name_cn'`
- [x] query_string / wildcard 转义（B11）
  - 新增 `Util/EsQueryString.php`：`escapeQueryString`、`escapeWildcard`
  - `buildWhereCondition` 的 `like`/`not like` 对用户值转义 `*` `?` `\` 后再把 `%`→`*`
  - `whereQueryString` 对 `$query` 做保留字符转义（或提供 `$escape=true` 默认 true）
- [x] `.keyword` mapping（B14）
  - `getFieldMapping()` 下钻时：若当前节点无 `properties[$part]` 但有 `fields[$part]`，则取 fields 子配置
- [x] 版本检查（B12）
  - `checkESVersion()`：仅当 `config['expected_version']` 非空且 `version_compare` 不相等时 warning
- [x] 为本 Task 编写单元测试
  - `tests/Unit/WhereClauseTest.php`：两参数 orWhere 生成 should+term；orWhereNull 存在；仅 should msm 被提升为 1；like 转义；keyword 子字段规则
  - `tests/Unit/EsUtilTest.php`：isEnglish/isNumber/isChinese；getKeyField 中文 MIXED→name_cn
  - 运行: `vendor/bin/phpunit tests/Unit/WhereClauseTest.php tests/Unit/EsUtilTest.php`
  - 预期: 全部通过

**检查步骤:**
- [x] DSL 断言通过
  - `vendor/bin/phpunit tests/Unit/WhereClauseTest.php tests/Unit/EsUtilTest.php`
  - 预期: OK

---

### Task 2: 缓存、分页、构造性能与 count/collapse

**背景:**
缓存击穿返回空、full-result 键不一致、search_after 死循环、collapse+count 400、闭包子查询重复打 ES，是包可用性的第二组阻塞项。

**涉及文件:**
- 修改: `src/EsQueryBuilderIntegrated.php`
- 修改: `src/Iterators/SearchAfterIterator.php`
- 新建: `tests/Unit/CacheAndPaginationTest.php`
- 新建: `tests/Unit/SearchAfterIteratorTest.php`

**执行步骤:**
- [x] 新增 `newSubBuilder(): self`
  - 复制 client/index/config，设 `skip_bootstrap=true`，拷贝 `esFieldMapping`/`fieldAnalyzers`/`fieldPrefix`/`fieldsConfig`
  - `where(Closure)` / `orWhere(Closure)` / `whereNested()` 全部改用 `newSubBuilder()`（B8）
- [x] 静态 mapping 缓存（B8）
  - `private static array $mappingCache = []`
  - 构造非 skip 时：命中缓存则 `loadFieldMapping` 用缓存，否则 `getMapping` 后写入
  - 提供 `public static function clearMappingCache(?string $index=null): void` 供测试
- [x] 缓存重试回源（B4）
  - `retryGetCache()` 耗尽后：执行一次 `search(buildParams())` 并 `processResults` 返回（不加锁写缓存可选；建议短 TTL 写入）
- [x] 修复 full-result 缓存读写（B5）
  - `get()` 命中检查顺序：先 page key，再 full key；若 hit full key 则 `applyPaginationToCachedResult`
  - 写入逻辑保持 shouldCacheFullResult 分支
- [x] SearchAfterIterator（B6）
  - 构造末尾：若 builder 当前 limit<=0，则 `take(100)`
  - `buildParams`：当 `searchAfter` 非空且 limit<=0 时抛 `InvalidArgumentException`
- [x] count + collapse（B7）
  - `count()`：若 dsl 含 collapse，走 search size=0 + `returnSearchAggrCount`，读 `aggregations.total.value`
- [x] paginate 小修（B15）
  - 缓存命中日志移到 `if ($cachedResult)` 内；删除对未定义 `$pageSize` 的引用
- [x] clearIndexCache（B13）
  - 改为尝试 `Cache::getStore()` 是否有 `tags` 方法，或直接文档化；实现上用 `method_exists(Cache::getStore(), 'tags')` 时 flush
- [x] 单元测试
  - Cache 回源、full key 读写、Iterator 默认 page size、count+collapse 发 search 而非 count
  - 运行: `vendor/bin/phpunit tests/Unit/CacheAndPaginationTest.php tests/Unit/SearchAfterIteratorTest.php`

**检查步骤:**
- [x] 缓存/分页单测通过
  - `vendor/bin/phpunit tests/Unit/CacheAndPaginationTest.php tests/Unit/SearchAfterIteratorTest.php`
  - 预期: OK

---

### Task 3: 真实 ES 集成测试

**背景:**
Unit 只能证明 DSL；需在 Docker ES 8.12 验证适配器与端到端查询。

**涉及文件:**
- 新建: `tests/Integration/QueryBuilderIntegrationTest.php`
- 修改: `tests/TestCase.php`（可选：临时索引助手）
- 新建: `tests/Support/IntegrationIndex.php`

**执行步骤:**
- [x] `IntegrationIndex` 助手：create/delete index、bulk index 样例文档（含 text+keyword、nested 可选）
- [x] 用例：
  - term/match where 返回预期文档
  - paginate 第一页 size 正确
  - search_after 第二页不重复
  - distinct/collapse + count 不抛错且数量合理
- [x] 无密码或 `ES_INTEGRATION=0` 时整个类 skip
- [x] tearDown 删除临时索引
- [x] 运行: `vendor/bin/phpunit --testsuite Integration`

**检查步骤:**
- [x] 集成套件通过
  - `vendor/bin/phpunit --testsuite Integration`
  - 预期: OK
  - 失败排查: `php scripts/probe-es.php`；确认容器 `gsproject-elasticsearch` healthy

---

### Task 4: 文档、弃用标记与仓库卫生

**背景:**
保证宿主接入方式与实现一致，避免密钥与调试残留。

**涉及文件:**
- 修改: `README.md`
- 修改: `examples/ES使用.md`（两参数 orWhere、msm 说明）
- 修改: `src/EsQueryBuilderIntegrated.php`（`get1`/`whereNested1` 加 `@deprecated`）
- 新建: `CHANGELOG.md`

**执行步骤:**
- [x] README 补充：双客户端安装、skip_bootstrap、force_minimum_should_match、集成测试步骤
- [x] CHANGELOG：记录打包与 B1–B15 修复
- [x] 确认 `git check-ignore -v .env.testing` 命中
- [x] 删除无用临时文件；**删除** `get1()` 与 `whereNested1()` 及其仅被二者使用的死代码（B16）
- [x] 回写 `spec/global/constraints.md` / `features.md`：反映已删除 API 与新增配置项（`force_minimum_should_match` 等）

**检查步骤:**
- [x] `.env.testing` 被忽略
  - `git check-ignore -v .env.testing`
  - 预期: 输出忽略规则
- [x] 全量测试
  - `composer test`
  - 预期: OK

---

### Task 5: 验收

**前置条件:**
- Docker ES: `gsproject-elasticsearch` Up (healthy)，端口 9200
- `.env.testing` 已配置密码
- `composer install` 已完成

**端到端验证:**

1. 运行完整测试套件
   - `composer test`
   - 预期: Unit + Integration 全部通过
   - 失败排查: Task 1–3 对应测试文件

2. 探针确认集群
   - `php scripts/probe-es.php`
   - 预期: version.number 存在
   - 失败排查: Task 0 / Docker

3. 静态检查关键修复点仍在
   - `rg "func_num_args" src/EsQueryBuilderIntegrated.php`
   - `rg "newSubBuilder|mappingCache" src/EsQueryBuilderIntegrated.php`
   - `rg "orWhereNull" src/EsQueryBuilderIntegrated.php`
   - 预期: 均有匹配
   - 失败排查: Task 1–2

4. 密钥未入库
   - `git status --porcelain`
   - 预期: 无 `.env.testing` 被 track 为新增（应为 ignored）
   - 失败排查: Task 4

5. 归档
   - 执行 `/sdd-archive` 或按 `sdd-archive` skill 将本 feature 移入 `spec/archive/`
   - 预期: 设计/计划归档完成
