# 宿主日更全量重建 + 别名切换（约 800 万级）

> 宿主负责调度、分片、数据校验和回滚。本包提供建索引、批量写入和切换别名的[管理器](../README.md#文档与索引管理)。
> 伪代码骨架见 [`reindex/`](reindex/)（**不**参与 Composer autoload / 包测试）。

## 1. 目标与默认策略

| 项 | 默认 |
|----|------|
| 策略 | 每日离线**全量重建** → 校验门禁 → **原子切别名** |
| 日间增量 | **不做** Canal / 队列增量（可另开 feature） |
| 规模 | 约 **800 万** 文档，持续增长 → 必须队列分片 + 多 worker |
| 稳定入口 | 读写别名固定（示例：`products`）；应用永不写死当日物理索引名 |
| 保留 | 最近 **2** 个成功物理索引；失败不切流 |
| 盘空间 | 预留约 **2～3 倍** 单索引体积（新旧并存窗口） |

查询侧始终打别名（本包）：

```php
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;

$qb = new EsQueryBuilderIntegrated($client, 'products');
// 或显式：
$qb->useAlias('products');
```

使用 `app(\Lowell\EsQueryBuilder\Index\AliasManager::class)->switchTo('products', $newIndex)` 时，管理器会更新查询缓存版本并清理当前进程的 mapping。使用下文原生客户端骨架时，宿主需要调用 `EsQueryBuilderIntegrated::clearIndexCache('products')` 和 `EsQueryBuilderIntegrated::clearMappingCache('products')`。其他常驻进程也需要重新加载 mapping。

### 分批写入当天的新索引

由协调进程创建新索引，并将带有本次任务唯一标识的物理名传给每个工作进程。整个任务期间保持这个名称和索引不变。应用日常访问仍使用 `products` 别名。

```php
// $operations 逐条产生 ['action' => 'index', 'id' => $id, 'document' => $document]。
$bulk = app(\Lowell\EsQueryBuilder\Document\BulkManager::class);
foreach ($bulk->executeBatches($newIndex, $operations, [
    'require_physical_index' => true,
    'refresh' => false,
], 500) as $offset => $result) {
    if ($result['errors']) {
        throw new RuntimeException("第 {$offset} 批存在失败项，暂停切换并核对失败记录。");
    }
}
```

每批发送前都要读取索引元数据。`require_alias=true` 允许别名在两次请求之间指向新的写索引，不能和上面的物理目标校验一起开启。每次 `executeBatches()` 调用独立记录第一次看见的 UUID。跨任务或进程间需要由宿主保存目标身份，控制并发重建。元数据预检和写入存在时间间隔，期间禁止删除、重建或将写入重定向到其他索引。

汇总所有工作进程的结果后统一刷新，校验总量、关键字段和抽样查询。如果重建期间仍有在线写入，需在切换前追平增量并协调切换窗口。若超时、部分失败或目标异常，保留当前别名并核对已落库的业务 ID。

## 2. 架构总览

```text
Laravel Schedule (02:00)
        │ dispatch only
        ▼
 Cache lock  es:reindex:products
        │
        ▼
 ReindexOrchestratorJob
        │
        ├─ create physical index  products_YmdHis
        │    (replicas=0, refresh_interval=-1)
        ├─ fan-out ReindexChunkJob (id ranges)
        │         │
        │         ▼
        │    Queue workers (4～8) → MySQL cursor + ES bulk
        ├─ wait / tally by reindex_run_id
        ├─ restore settings + refresh
        ├─ ReindexGate (count + samples)
        │         ├─ fail → keep old alias, alert, keep failed index
        │         └─ pass → atomic _aliases switch
        └─ delete indexes beyond keep_n=2
```

应用流量始终：`Alias products` → 当前物理索引。

## 3. 命名与配置

| 角色 | 约定 | 示例 |
|------|------|------|
| 读写别名 | 稳定、长期不变 | `products` |
| 历史标记别名 | `{alias}__history`，只打在**成功切过**的索引上 | `products__history` |
| 物理索引 | `{index_prefix}{runId}` | `products_20260802020000_9f3a1c` |
| 运行 ID | `YmdHis` + 随机后缀，避免同秒重跑撞名 | `20260802020000_9f3a1c` |

建议宿主配置（示意 `config/elasticsearch_reindex.php`）：

| 键 | 默认值 | 说明 |
|----|--------|------|
| `alias` | `products` | 读写别名 |
| `index_prefix` | `products_` | 物理名 = index_prefix + runId |
| `lock_key` | `es:reindex:products` | 互斥锁 |
| `lock_ttl_seconds` | `21600` | 6h，覆盖整次窗口 |
| `mysql_chunk_size` | `2000` | 主键游标每批行数（1000～5000） |
| `es_bulk_size` | `800` | 单次 bulk 文档数（500～1000） |
| `id_range_span` | `50000` | 每个 ChunkJob 覆盖的 id 跨度 |
| `workers_hint` | `6` | 建议并发 worker 数（4～8，按压测调） |
| `keep_n` | `2` | 保留最近 N 个**带历史别名**的成功索引 |
| `wait_timeout_seconds` | `18000` | 等待全部 chunk 的上限，超时即失败不切流 |
| `wait_poll_ms` | `2000` | 轮询间隔（用 `Bus::batch` 回调时可忽略） |
| `count_tolerance_ratio` | `0` | 条数允许相对误差；业务无软对齐需求时保持 0 |
| `schedule_cron` | `0 2 * * *` | 仅 dispatch Orchestrator |

## 4. 宿主模块拆分

```text
app/Services/Elasticsearch/
  IndexManager.php          # create / put settings / delete
  AliasSwitcher.php         # atomic _aliases
  DocumentBuilder.php       # MySQL 行 → ES 文档（对照 ProductDocument）
  ReindexGate.php           # count + 抽样校验
  ReindexRunStore.php       # reindex_run_id 进度（Cache 或 DB）
app/Jobs/Elasticsearch/
  ReindexOrchestratorJob.php
  ReindexChunkJob.php
app/Console/Commands/
  EsReindexProductsCommand.php   # 手工触发同一流水线
config/elasticsearch_reindex.php
```

对照骨架（本仓库，非 autoload）：

| 文件 | 对应宿主职责 |
|------|----------------|
| [`reindex/ReindexOrchestrator.php`](reindex/ReindexOrchestrator.php) | 加锁、建索引、切分 id、汇总、门禁、切别名、清理 |
| [`reindex/ReindexChunkJob.php`](reindex/ReindexChunkJob.php) | 区间内游标读 MySQL → 装配 → bulk |
| [`reindex/AliasSwitcher.php`](reindex/AliasSwitcher.php) | 原子 `_aliases` |
| [`reindex/IndexManager.php`](reindex/IndexManager.php) | 创建/调 settings/删索引 |
| [`reindex/ReindexGate.php`](reindex/ReindexGate.php) | 条数与抽样门禁 |
| [`reindex/config.example.php`](reindex/config.example.php) | 配置默认值 |

复制到宿主后改为 `App\...` 命名空间，并用 Laravel `Job` / `Cache::lock` / 容器注入替换示意代码。

## 5. 流水线步骤

### 5.1 调度

```php
// routes/console.php 或 Kernel::schedule
$schedule->job(new ReindexOrchestratorJob)->dailyAt('02:00');
// 或：Artisan::command → dispatch Orchestrator
```

**禁止**在 schedule 进程内同步灌 800 万文档；只负责投递 Job。

### 5.2 互斥

```php
$lock = Cache::lock(config('elasticsearch_reindex.lock_key'), $ttl);
if (!$lock->get()) {
    // 告警：上次未完成或重叠触发
    return;
}
try {
    // orchestrate...
} finally {
    $lock->release();
}
```

### 5.3 创建物理索引

- body 与线上一致（教学对照 [`es/index-mapping.json`](es/index-mapping.json) / `ProductDocument::indexBody()`）。
- 灌数前覆盖 settings：`number_of_replicas: 0`，`refresh_interval: -1`。
- 全部 chunk 成功后：恢复副本数与 `refresh_interval`，再 `indices.refresh`。

### 5.4 分片灌数（800 万关键）

1. 对「应同步集合」查 `MIN(id)` / `MAX(id)`（及 `COUNT(*)` 供进度分母）。
2. 按 `id_range_span`（默认 50000）切成闭开区间 `[from, to)`，每个区间一个 `ReindexChunkJob`。
3. Job 内：`WHERE id >= :from AND id < :to AND <业务过滤> ORDER BY id`，再按 `mysql_chunk_size` 游标推进。
4. nested 子表按本批父 id **IN 批量预取**，用 `ProductDocument::fromMysql` 同类逻辑装配，避免 N+1。
5. 按 `es_bulk_size` 调用 ES `bulk`；失败可 Job 级重试（同一 `reindex_run_id` + 区间幂等：同一 `_id` 覆盖写）。
6. Worker 并发建议 **4～8**；主库灌数时加小 sleep 或改读只读副本。

> 上述切分假设主键是**单调递增整型**。UUID / 雪花字符串主键请换切分维度（`created_at` 区间或 `CRC32(pk) % N` 取模），不要照搬 `id > ?` 游标。

进度：每个 chunk 完成时对 `reindex_run_id` 递增 `completed_chunks` / `indexed_docs`，失败时递增 `failed_chunks`。Orchestrator 读到的进度形如 `['done' => bool, 'failed' => int]`：

- 有失败 chunk → 立刻终止，不切别名。
- 超过 `wait_timeout_seconds` 仍未完成 → 视为失败，不切别名。
- 生产优先用 `Bus::batch(...)->then(...)`/`->catch(...)` 替代轮询；骨架里的轮询**必须**带超时。

### 5.5 校验门禁（切别名前必过）

| 检查 | 规则 |
|------|------|
| 条数 | `GET new_index/_count`（可加与线上一致的 query）与 MySQL 应同步 `COUNT(*)` 比较；默认 `count_tolerance_ratio = 0` 即必须相等 |
| 抽样 | 随机抽 N 条主键：DB 装配文档的 `criticalFields`（含 nested 数组）逐字段比对 ES `_source`，只比 `id` 会给出假绿灯 |
| 失败 | **不调用**别名切换；告警；保留失败物理索引；别名仍指向旧索引 |

### 5.6 原子切别名

一次 `_aliases` 请求完成切换（见 [`AliasSwitcher`](reindex/AliasSwitcher.php)）：

- `remove`：别名当前指向的**全部**索引（防止历史上误挂多索引导致切换后仍双读）
- `add`：新物理索引上的 `products`
- `add`：新物理索引上的 `products__history`（成功标记，供清理区分成功/失败索引）

若别名尚不存在（首次），只有 `add` 动作。

### 5.7 清理与回滚

- 只在**带 `products__history` 的成功索引**里按名称（含 `YmdHis`）排序，保留最近 `keep_n=2` 个，删除更旧者。
- 门禁失败或超时留下的索引没有历史别名，**不会被自动删除**，由运维排查后手工清理。
- **回滚**：对上一成功物理索引再执行一次 `switchTo`（指回旧索引），并失效查询缓存。

## 6. 容量与运维（800 万+）

| 主题 | 建议 |
|------|------|
| 窗口时长 | 用「文档数 ÷ (bulk_size × workers × 每秒 bulk 批次数)」粗估；窗口不够则加 worker、加大 bulk，或加只读库 |
| ES | 灌数期关副本；结束后再开副本；`forcemerge` 非必须，避免业务高峰执行 |
| MySQL | 优先只读副本；主库需限流 |
| 可观测 | `reindex_run_id`、已灌/总数、失败区间、校验 diff、切别名耗时；失败告警 |
| 增长 | 文档继续增大时优先调 `workers_hint` / `id_range_span` / 硬件，而不是改回单进程 |

## 7. 明确不做

- 本包 **不** 提供 Schedule、Job、锁、别名 API 封装。
- 本文主路径 **不含** Canal / Scout 日间增量。
- 示例骨架 **不** 加入包 autoload，**不** 进 PHPUnit。

## 8. 落地检查清单

- [ ] 配置别名、`keep_n`、chunk/bulk/区间参数
- [ ] Schedule 仅 dispatch Orchestrator；queue worker 数 ≥ `workers_hint`
- [ ] 等待逻辑有超时与失败终止（或已改用 `Bus::batch` 回调）
- [ ] 灌数期 replicas=0、refresh_interval=-1，结束后恢复并 refresh
- [ ] 门禁失败时别名未切换，且有告警；失败索引未被自动删除
- [ ] 成功后应用只查别名；缓存 version 已更新
- [ ] 盘空间按 2～3 倍单索引预留；可手工回滚到上一物理索引
