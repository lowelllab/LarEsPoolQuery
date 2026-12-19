# 完整实例：从 SQL 到索引到查询

本目录**不参与** Composer autoload / 包测试，供宿主对照落地。权威联调命令：`composer test:e2e`（完整 12 条数据）。

## 使用边界说明

> 先读本节再对照配方，避免把示例当成「万能 SQL/ORM」或把包职责扩到同步/分析器运维。

### 包做什么 / 不做什么

| 范围内 | 范围外（宿主自建） |
|--------|-------------------|
| 链式拼装 ES bool DSL 并执行 search/count | MySQL 读写、CDC、定时全量/增量同步 |
| 7.17 / 8.x / 9.x 客户端适配、分页、结果缓存 | 自动化调度、ILM、切换时机及回滚策略 |
| 文档增删改、批量与按条件操作、索引和别名管理 | 业务数据装配、mapping 设计、上线前数据核验 |
| nested / filter / match 等查询语义 | 自定义 analyzer、同义词、IK 安装与调参 |
| 与 Laravel Cache / Pagination 集成 | 业务权限、多租户隔离、审计 |

本包**不是** Eloquent、**不是** SQL 翻译器：不支持 `join` / `union` / `lock`（调用即 `RuntimeException`）。SQL 仅作「业务条件对照」，真正执行的是 ES DSL。

### 本目录（examples）边界

- **不**加入 Composer autoload，**不**进 PHPUnit；复制到宿主后改命名空间与配置。
- 由 `composer test:e2e` 末尾的 [`scripts/e2e-examples-check.php`](../scripts/e2e-examples-check.php) 单独校验 `ProductDocument` / `QueryRecipes` 可跑通（脚本不属于 PHPUnit 套件）。
- `sql/*`、`es/index-mapping.json` 是**教学用最小模型**，字段名/类型以你线上 mapping 为准。
- `ProductDocument` / `QueryRecipes` 是对照代码，不保证覆盖全部业务字段。
- 完整 12 条数据与断言以 `composer test:e2e` 为准；`seed-sample.sql` 只含子集。

### 数据与同步边界

- ES 文档必须由宿主从 MySQL（或其它源）**装配后 bulk**；包不监听 binlog。
- MySQL `group_key` → ES `group`：列名与字段名可以不同，查询必须用 **ES 字段名**。
- 软删、上下架以**已写入文档**为准；只改库不刷 ES 会出现读写不一致。
- nested 数组在文档内是「快照」；子表变更后需重新索引该商品文档。
- **日更全量重建与别名切换**可参考 [`daily-reindex-alias-switch.md`](daily-reindex-alias-switch.md) 与骨架 [`reindex/`](reindex/)。宿主调度和核验数据后，可用 `AliasManager::switchTo()` 切换别名。

### Mapping / 字段类型边界

| 场景 | 正确做法 | 常见误用 |
|------|----------|----------|
| 已是 `keyword` 的字段（如 `group`） | `where('group', '=', 'B')` | `group.keyword`（未映射 → 0 命中） |
| `text` 精确等值 | `name_cn.keyword` + `=` / `term` | 对 `text` 直接 `=` 却期望整词 |
| 全文模糊 | `match` / `multi_match` | 对 `text` 用 `%词%` like（分词后常无效） |
| keyword 前缀 | `uniqid.keyword` + `like 'P-%'` | 前导通配 `*foo`（贵且易打满集群） |
| 参数名+值 | **同一** `whereNested` 内 AND | 拆成两个独立条件跨元素误配 |

分析器决定 `match` 分词结果（如「蓝色」→「蓝」「色」）；换分析器后命中集合会变，属 ES 侧行为，非构建器 bug。

### 查询 DSL 边界

1. **`filter` + `should`**：`force_minimum_should_match` **不会**在存在 filter 时自动补 msm → 必须显式 `minimumShouldMatch(1)`，否则 should 只加分、不强制命中。
2. **多层闭包 OR**：`where(fn)` + 多个 `orWhere(fn)` 易产生多余 bool；优先顶层扁平 `should`（见 `QueryRecipes::nestedOrQuery`）。
3. **计分 vs 过滤**：状态、部门、软删放 `filter`；相关性关键词放 `must`/`should`。
4. **空 bool 子句**：`toSql()` 可能仍带空的 `must`/`should` 数组，ES 忽略；勿据此判断「条件丢失」。
5. **`like`**：会转义用户 `*` `?` `\` 再转 wildcard；不要把未校验的 leading-wildcard 直接暴露给公网搜索框。

### 分页 / 缓存 / 性能边界

- `from/size` 受 `max_result_window`（默认 10000）限制；深分页用 `search_after`（必须先 `orderBy` 且 `take/size > 0`）。
- `scroll` 适合批处理，不适合用户随意跳页。
- `collapse` 时 `count()` 走 cardinality，不是简单 `_count`。
- 结果缓存键含 index/version/dsl/分页；数据变更要靠 `setVersion` 或失效策略，包不自动感知 MySQL 变更。
- Redis 非硬依赖；多机部署建议宿主 `CACHE_DRIVER=redis` 以共享缓存与锁。

### 运行环境边界

- PHP ^8.2，Laravel Illuminate 11 / 12（Cache、Pagination、Support）。
- ES 7.17、8.x、9.x 共用本包。宿主应显式约束一个与集群匹配的 `elasticsearch/elasticsearch` 版本，详见[安装说明](../README.md#安装)。
- 密钥只来自环境变量 / `.env` / `.env.testing`，禁止写入仓库。
- Integration / E2E 无密码或 `ES_INTEGRATION=0` 时应 skip，不得当失败。

硬约束全文：[`spec/global/constraints.md`](../spec/global/constraints.md)。API 速查：[`USAGE.md`](USAGE.md)。

---

## 目录

| 路径 | 说明 |
|------|------|
| [`sql/schema.sql`](sql/schema.sql) | MySQL 表结构 |
| [`sql/seed-sample.sql`](sql/seed-sample.sql) | 精简样例数据 |
| [`es/index-mapping.json`](es/index-mapping.json) | ES 索引 settings + mappings |
| [`ProductDocument.php`](ProductDocument.php) | MySQL 行 → ES 文档 |
| [`QueryRecipes.php`](QueryRecipes.php) | 查询配方（嵌套 OR / 精确 filter / 模糊） |
| [`USAGE.md`](USAGE.md) | 构建器 API 速查与 DSL 形态 |
| [`daily-reindex-alias-switch.md`](daily-reindex-alias-switch.md) | 宿主日更全量重建 + 别名切换（800 万级） |
| [`reindex/`](reindex/) | 上述流水线伪代码骨架（非 autoload） |

```text
MySQL (esqb_product*)  --JOIN/装配-->  ES Document  --bulk-->  Index
                                                          |
                                                     QueryRecipes
                                                          |
                                                     toSql() / get()
```

---

## 1. MySQL（SQL）

### 1.1 建表

见 [`sql/schema.sql`](sql/schema.sql)。要点：

- 主表 `esqb_product`，参数/属性/价格拆表
- 列名 `group_key`（避免保留字 `GROUP`）→ ES 字段 `group`
- 参数、属性、价格在 ES 中均为 **nested**

### 1.2 样例数据

见 [`sql/seed-sample.sql`](sql/seed-sample.sql)。关键行：

| uniqid | 用途 |
|--------|------|
| `P-SOFA-001` / `P-SOFA-002` | 模糊搜索、父子 |
| `P-CHAIR-001` | 逐层精确 filter 命中目标 |
| `P-TABLE-001` | nested「橡木」 |
| `P-DESK-EN` | nested 长度=120 |
| `P-SOFA-DEL` | `deleted_at` 非空，应被 filter 掉 |

完整 12 条：`scripts/e2e-fixtures.php`。

### 1.3 业务侧可读 SQL（对照，非同步用）

```sql
-- 上架且未删除
SELECT * FROM esqb_product
WHERE deleted_at IS NULL AND status = 1;

-- 参数：颜色=蓝色 且 材质=实木（SQL 需自连，ES 用两层 nested）
SELECT p.*
FROM esqb_product p
WHERE p.deleted_at IS NULL AND p.status = 1
  AND p.group_key = 'B' AND p.category_id = 100
  AND EXISTS (
    SELECT 1 FROM esqb_product_param a
    WHERE a.product_id = p.id AND a.name_cn = '颜色' AND a.value_cn = '蓝色'
  )
  AND EXISTS (
    SELECT 1 FROM esqb_product_param b
    WHERE b.product_id = p.id AND b.name_cn = '材质' AND b.value_cn = '实木'
  );
-- 预期：P-CHAIR-001
```

---

## 2. 索引（Elasticsearch）

### 2.1 Mapping

见 [`es/index-mapping.json`](es/index-mapping.json)。字段策略：

| 类型 | 字段示例 | 查询建议 |
|------|----------|----------|
| `integer` | `status`, `category_id` | `term` / `=` |
| `keyword` | `group`, `parent_uniqid` | `term`；勿再加 `.keyword` |
| `text` + `.keyword` | `name_cn`, `product_param.value_cn` | 模糊 `match`；精确 `*.keyword` + `term` |
| `nested` | `product_param`, `prices` | 必须用 `whereNested`，名值同层 |

### 2.2 创建索引

```php
use Examples\ProductDocument;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Index\IndexManager;

$client = EsClientFactory::fromConfig(config('elasticsearch.client'));
$index = 'lowell_esqb_e2e_product'; // 或 config('elasticsearch.prefix') . 'product'

$indices = new IndexManager($client);
if (!$indices->exists($index)) {
    $indices->create($index, ProductDocument::indexBody());
}
```

curl 等价：

```bash
curl -u elastic:$ES_PASSWORD -X PUT "http://127.0.0.1:9200/lowell_esqb_e2e_product" \
  -H "Content-Type: application/json" \
  --data-binary @examples/es/index-mapping.json
```

---

## 3. 同步（SQL → 文档 → bulk）

```php
use Examples\ProductDocument;
use Lowell\EsQueryBuilder\Document\BulkManager;

// $product = esqb_product 一行（含 group_key）
// $params / $attrs / $prices = 子表行数组
$doc = ProductDocument::fromMysql($product, $params, $attrs, $prices);

$result = (new BulkManager($client))->indexMany($index, [
    ['id' => $doc['id'], 'document' => $doc],
], ['refresh' => 'wait_for']);
if ($result['errors']) {
    throw new RuntimeException("Failed to index {$result['failed']} product(s).");
}
```

文档形态（节选，`P-CHAIR-001`）：

```json
{
  "id": 3,
  "uniqid": "P-CHAIR-001",
  "name_cn": "蓝色实木餐椅",
  "status": 1,
  "group": "B",
  "category_id": 100,
  "deleted_at": null,
  "product_param": [
    { "type": 1, "name_cn": "颜色", "value_cn": "蓝色", "value_en": "Blue" },
    { "type": 1, "name_cn": "材质", "value_cn": "实木", "value_en": "Solid Wood" },
    { "type": 1, "name_cn": "长度", "value_cn": "45", "value_en": "45" }
  ],
  "prices": [{ "profit": 30, "salesPrice": 560 }]
}
```

一键灌数 + 测查询：`composer test:e2e`（实现见 `tests/Integration/MysqlToEsE2eTest.php`）。

---

## 4. 查询（Query Builder）

```php
use Examples\QueryRecipes;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;

$qb = new EsQueryBuilderIntegrated($client, $index, config('elasticsearch.query_builder', []));

// 4.1 嵌套 OR：名称「蓝色|桌」OR 参数橡木 OR (长度=120)
QueryRecipes::nestedOrQuery(clone $qb)->toSql();

// 4.2 逐层精确 filter → 预期 P-CHAIR-001
QueryRecipes::layeredExactFilter(clone $qb)->get();

// 4.3 多条件模糊 OR / AND
QueryRecipes::fuzzyMultiOr(clone $qb)->get();
QueryRecipes::fuzzyMultiAnd(clone $qb)->get();
```

> `EsQueryBuilderIntegrated` 若不可 clone，请每次 `new` 再套 Recipe。

### 配方与探针

| 配方 | 方法 | 探针 |
|------|------|------|
| 嵌套 OR | `QueryRecipes::nestedOrQuery` | `php scripts/probe-complex-query.php` |
| 逐层精确 | `QueryRecipes::layeredExactFilter` | `php scripts/probe-layered-filter.php` |
| 模糊 OR/AND | `fuzzyMultiOr` / `fuzzyMultiAnd` | `php scripts/probe-fuzzy-multi.php` |
| 分页 from/size + search_after | （见 USAGE §5） | `php scripts/probe-pagination.php` |

DSL 细节、bool 语义、缓存/分页见 [`USAGE.md`](USAGE.md)。

### 关键规则（易错）

1. 有 `filter` + `should` 时必须 `minimumShouldMatch(1)`。
2. 参数「名 AND 值」必须在**同一** `whereNested` 内。
3. `group` 已是 keyword，写 `group` 不要写 `group.keyword`。
4. 全文用 `match`；`like` 只适合 keyword 前缀。

---

## 5. 本地环境

```bash
cp .env.testing.example .env.testing   # ES_* / DB_*
composer install
composer test:e2e                      # MySQL 13306 → ES 9200 全链路
```

默认：MySQL `127.0.0.1:13306` / `estest`；ES `http://127.0.0.1:9200`；索引 `lowell_esqb_e2e_product`。
