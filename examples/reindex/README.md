# 日更重建骨架（非 autoload）

对照文档：[`../daily-reindex-alias-switch.md`](../daily-reindex-alias-switch.md)。

| 文件 | 说明 |
|------|------|
| `config.example.php` | 默认参数（chunk / bulk / keep_n 等） |
| `IndexManager.php` | 建索引、settings、删除 |
| `AliasSwitcher.php` | 原子 `_aliases` |
| `ReindexGate.php` | 条数 + 抽样门禁 |
| `ReindexChunkJob.php` | 单 id 区间游标 + bulk |
| `ReindexOrchestrator.php` | 加锁后的编排（锁由宿主 Cache 提供） |

复制到 Laravel 宿主后改命名空间，并用 Queue / `Cache::lock` / `Bus::batch` 替换示意中的同步等待。
