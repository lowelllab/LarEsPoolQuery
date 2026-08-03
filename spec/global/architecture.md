# 架构全景

## 系统组件
- **EsQueryBuilderIntegrated** — 核心查询构建与执行
- **EsClientInterface + Adapters** — 7.x/8.x 客户端适配与响应归一
- **EsClientFactory** — 按已安装客户端自动选择 Adapter
- **EsUtil / EsQueryString** — 语种判断与查询字符串安全转义
- **SearchAfterIterator** — search_after 顺序分页迭代
- **EsQueryBuilderServiceProvider** — Laravel 容器绑定与配置合并

## 模块划分
| 模块 | 路径 | 职责 |
|------|------|------|
| Builder | `src/EsQueryBuilderIntegrated.php` | DSL、分页、缓存、聚合 |
| Client | `src/Client/*`, `src/Contracts/*` | 官方客户端适配 |
| Util | `src/Util/*` | 字符串/转义工具 |
| Iterator | `src/Iterators/*` | search_after 迭代 |
| Provider | `src/Providers/*` | Laravel 集成 |
| Examples | `examples/README.md` + sql/es/QueryRecipes | 非包代码：SQL→索引→同步→查询完整实例 |

## 数据流
宿主 Request → Builder（bool DSL）→ EsClientInterface → ES HTTP API → array 响应 → processResults → Collection / LengthAwarePaginator（→ 可选 Cache）

## 部署拓扑
- 开发：本机 PHP + Docker `gsproject-elasticsearch:9200`
- 包本身无独立进程；随宿主 PHP-FPM/Octane/队列 Worker 部署

---
*最后更新: 2026-08-02 — examples 完整实例重构*
