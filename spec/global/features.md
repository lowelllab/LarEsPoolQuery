# 已有功能清单

## 查询构建
- where / orWhere / when / whereIn / whereBetween / whereNull / nested
- match / match_phrase / multi_match / query_string / dis_max / prefix / wildcard
- orderBy / select（含 as 别名）/ skip / take
- distinct(collapse) / aggregate / script_fields
- preference / switchIndex / useAlias

## 分页与遍历
- from/size paginate
- search_after（last_sort / Iterator）
- scrollPaginate（批量场景）

## 客户端兼容
- elasticsearch-php 7.x / 8.x 双适配
- 响应统一为 array
- 集群节点池：失败切换下一节点、dead 探活复活、8.x 软嗅探 / 7.x sniff_on_start

## 缓存
- 查询结果缓存、锁防击穿、策略 TTL、version 失效
- `clearIndexCache()` 索引级缓存版本失效（不依赖 Cache tags）

## 示例（非包功能）
- `examples/README.md` — SQL→索引→同步→查询完整实例入口
- `examples/sql/*`、`examples/es/index-mapping.json`、`ProductDocument.php`、`QueryRecipes.php`（由 `scripts/e2e-examples-check.php` 校验，不进 PHPUnit）
- `examples/USAGE.md` — 查询构建器 API 速查
- `examples/daily-reindex-alias-switch.md` + `examples/reindex/*` — 宿主日更全量重建 + 别名切换（800 万级）

## 已完成
- F001 composer-package-hardening：Composer 包化、双客户端、正确性修复、Unit/Integration、删除 get1/whereNested1
- 深度审查修复：结果整形 `_sort`、full-result 缓存判定、索引级缓存失效、nested 空值前缀、索引切换重载 mapping、配置布尔归一、探活/嗅探 SSL 一致、深分页与 scroll 语义
- 配置与可观测性收口：`prefix` / `cache_ttl` / `skip_bootstrap` 真正生效、`esdsl` 日志通道回退、msm 归一不再污染缓存键、`like` 走 keyword 子字段、`_source` 缺失容错、删除 `normalizeParams`/`estimateResultSize`
- 测试收口：`ES_INTEGRATION` 默认关闭、E2E 追加 examples 校验、index body 漂移守卫、GitHub Actions 覆盖 PHP 8.1–8.3 与 ES 7.17/8.15

---
*最后更新: 2026-08-02 — 深度审查修复 + 日更重建示例 + 配置/日志/示例覆盖收口*
