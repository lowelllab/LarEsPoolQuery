# 领域：Elasticsearch 查询构建器

## 定位
Composer 可安装的 Laravel 风格 ES DSL 构建与执行层，屏蔽官方客户端 7/8 差异。

## 核心类型
- `EsQueryBuilderIntegrated` — DSL / 分页 / 缓存
- `EsClientInterface` + `Elasticsearch7Adapter` / `Elasticsearch8Adapter` / `EsClientFactory`
- `EsUtil` / `EsQueryString` — 语种与转义
- `SearchAfterIterator` — search_after 顺序遍历

## 关键决策（F001）
- 仅 should + msm=0 → 默认强制 msm=1
- 子查询必须 `newSubBuilder()` + mapping 缓存
- 缓存击穿回源；删除 `get1`/`whereNested1`
- Integration 对接本机 Docker ES 8.12@9200

## 关联归档
- `spec/archive/feature_20260802_F001_composer-package-hardening/`
