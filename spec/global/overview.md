# 项目概述

## 项目目标
提供可 Composer 安装的 Laravel 风格 Elasticsearch 查询构建器，屏蔽 7.x/8.x 官方客户端差异，支持链式 DSL、分页、缓存与 nested 查询，并以测试保障正确性。

## 核心用户
- 宿主 Laravel / illuminate 应用的后端开发者
- 需要将 Eloquent 习惯迁移到 ES 查询的业务团队

## 系统边界
- **包内:** DSL 构建、客户端适配、Laravel 分页对象、可选查询缓存
- **包外:** 索引 mapping 设计、数据同步（Canal/Scout 等）、业务 Model、IK 分词插件安装
- **外部依赖:** Elasticsearch 集群、（可选）Laravel Cache 驱动、宿主配置

## 核心业务流程
1. 宿主安装包并选择 elasticsearch-php 7 或 8
2. 通过 ServiceProvider / `EsClientFactory` 获得 `EsClientInterface`
3. 使用 `EsQueryBuilderIntegrated` 链式构建查询并 `get`/`paginate`
4. 测试：Unit 断言 DSL；Integration 打真实 ES

---
*最后更新: 2026-08-02*
