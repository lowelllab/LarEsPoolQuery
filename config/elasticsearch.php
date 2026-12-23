<?php

return [
    // 由 ServiceProvider 在解析 default_index 时自动前置（default_index 已含前缀时不重复拼接）
    'prefix' => env('ES_INDEX_PREFIX', ''),
    'default_index' => env('ES_DEFAULT_INDEX', 'products'),

    'client' => [
        // Comma-separated seed nodes, e.g. http://es1:9200,http://es2:9200,http://es3:9200
        'hosts' => array_values(array_filter(array_map('trim', explode(',', env('ES_HOSTS', 'http://127.0.0.1:9200'))))),
        'username' => env('ES_USERNAME'),
        'password' => env('ES_PASSWORD'),
        // 交由工厂统一校验，避免拼写错误的字符串被提前转换为 false。
        'ssl_verification' => env('ES_SSL_VERIFICATION', true),
        // 查询默认按节点数重试。适配器的文档、批量、索引和别名写操作只发送一次。
        'retries' => env('ES_RETRIES'),
        // 秒，最小 0.001。一次适配器调用的所有主请求和节点探测共享总预算。
        'connect_timeout' => env('ES_CONNECT_TIMEOUT', 2),
        'request_timeout' => env('ES_REQUEST_TIMEOUT', 30),
        'total_timeout' => env('ES_TOTAL_TIMEOUT', 60),
        'probe_timeout' => env('ES_PROBE_TIMEOUT', 2),
        'observability' => [
            // 默认关闭。绑定 TelemetryObserver 后自动开启，显式 false 可统一停用。
            'enabled' => env('ES_OBSERVABILITY_ENABLED'),
            // 额外分析每次 search/count 的 DSL，需同时启用观测。
            'dsl_metrics' => env('ES_DSL_METRICS', false),
            'slow_ms' => env('ES_SLOW_REQUEST_MS', 1000),
        ],

        'node_pool' => [
            // Ping dead nodes (HEAD /) and bring them back into rotation when online
            'resurrect' => filter_var(env('ES_NODE_RESURRECT', true), FILTER_VALIDATE_BOOLEAN),
            // ES PHP 7.x native sniff-on-start / SniffingConnectionPool
            'sniff_on_start' => filter_var(env('ES_SNIFF_ON_START', false), FILTER_VALIDATE_BOOLEAN),
            // ES PHP 8.x/9.x soft sniff via GET /_nodes/http; 0 = disabled; seconds between refreshes
            'sniff_interval' => (int) env('ES_SNIFF_INTERVAL', 0),
            // 每轮最多探测的非种子地址数，以及嗅探请求和健康探测共用的秒数。
            'sniff_max_hosts' => env('ES_SNIFF_MAX_HOSTS', 256),
            'sniff_timeout' => env('ES_SNIFF_TIMEOUT', 5),
        ],
    ],

    // 仅在有权使用 semantic_text 且已配置推理端点的部署上启用。其他功能可按 EsFeature 的值单独关闭。
    'features' => [
        'semantic_search' => env('ES_SEMANTIC_SEARCH_ENABLED', false),
    ],

    'write' => [
        // eventual 沿用原有刷新选项。searchable 默认单条及每批 wait_for、按条件 true，禁止关闭刷新。
        'visibility' => env('ES_WRITE_VISIBILITY', 'eventual'),
        // 禁用自动刷新时使用 true，避免 wait_for 持续等待。按条件写入只支持 true / false。
        'refresh' => env('ES_WRITE_REFRESH'),
        'by_query_refresh' => env('ES_BY_QUERY_REFRESH'),
    ],

    'query_builder' => [
        'log_queries' => filter_var(env('ES_LOG_QUERIES', false), FILTER_VALIDATE_BOOLEAN),
        'throw_exceptions' => filter_var(env('ES_THROW_EXCEPTIONS', true), FILTER_VALIDATE_BOOLEAN),
        'cache_enabled' => filter_var(env('ES_CACHE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // 基准 TTL：default 策略下复杂查询用该值、简单查询用 6 倍；custom 策略直接使用该值
        'cache_ttl' => (int) env('ES_CACHE_TTL', 300),
        'cache_prefix' => env('ES_CACHE_PREFIX', 'es_query_'),
        // 动态租户或角色应在创建每个 QueryBuilder 时传入对应的作用域。
        'cache_scope' => env('ES_CACHE_SCOPE', ''),
        'cache_strategy' => env('ES_CACHE_STRATEGY', 'default'),
        'cache_full_result_threshold' => (int) env('ES_CACHE_FULL_RESULT_THRESHOLD', 1000),
        // 按实际结果决定是否写入缓存。null 不限制，不截断查询结果。
        'cache_max_rows' => env('ES_CACHE_MAX_ROWS'),
        'cache_max_bytes' => env('ES_CACHE_MAX_BYTES'),
        'cache_retry_max' => (int) env('ES_CACHE_RETRY_MAX', 3),
        'cache_retry_delay' => (int) env('ES_CACHE_RETRY_DELAY', 200000),
        'lock_ttl_factor' => (float) env('ES_LOCK_TTL_FACTOR', 1.5),
        'max_result_window' => (int) env('ES_MAX_RESULT_WINDOW', 10000),
        // 每页最多扫描的 search 请求数，包含预读。达到限制且仍需续扫时显式报错。
        'cursor_max_requests' => env('ES_CURSOR_MAX_REQUESTS', 100),
        'expected_version' => env('ES_EXPECTED_VERSION', null),
        // 秒。默认仅工厂连接复用 30 秒。0 强制每次构造都探测，临时客户端需显式开启。
        'server_info_ttl' => env('ES_SERVER_INFO_TTL'),
        // 每个客户端的进程内 LRU 容量，Mapping 按作用域和索引分别计数。容量或秒数为 0 时禁用对应复用。
        'server_info_cache_max_entries' => env('ES_SERVER_INFO_CACHE_MAX_ENTRIES', 32),
        'mapping_cache_max_entries' => env('ES_MAPPING_CACHE_MAX_ENTRIES', 64),
        'mapping_cache_ttl' => env('ES_MAPPING_CACHE_TTL', 300),
        // 跳过构造时的 info + getMapping 往返（子查询自动开启；宿主一般保持 false）
        'skip_bootstrap' => filter_var(env('ES_SKIP_BOOTSTRAP', false), FILTER_VALIDATE_BOOLEAN),
        // like/wildcard 打在 text 的 keyword 子字段上（analyzed text 上的 wildcard 基本无效）
        'like_prefers_keyword_subfield' => filter_var(env('ES_LIKE_PREFERS_KEYWORD_SUBFIELD', true), FILTER_VALIDATE_BOOLEAN),
        // 兼容旧版的 trim()。SKU 等字段的首尾空白有业务含义时可开启。
        'like_preserve_whitespace' => filter_var(env('ES_LIKE_PRESERVE_WHITESPACE', false), FILTER_VALIDATE_BOOLEAN),
        'force_minimum_should_match' => filter_var(env('ES_FORCE_MINIMUM_SHOULD_MATCH', true), FILTER_VALIDATE_BOOLEAN),
        'optimization' => [
            'enabled' => env('ES_DSL_OPTIMIZE', true),
            'remove_empty_clauses' => true,
            'deduplicate_filters' => true,
            'simplify_bool' => true,
            // 仅在无评分上下文合并等价的精确 OR。应用需评估索引的 max_terms_count。
            'merge_exact_terms' => env('ES_DSL_MERGE_EXACT_TERMS', false),
            // 同一子对象内的多值 OR。仅在不参与评分且只要求命中一次时启用。
            'merge_nested_terms' => env('ES_DSL_MERGE_NESTED_TERMS', false),
            'complexity' => [
                'enabled' => true,
                'mode' => env('ES_DSL_LIMIT_MODE', 'warn'),
                'max_depth' => env('ES_DSL_MAX_DEPTH'),
                'max_nested' => env('ES_DSL_MAX_NESTED'),
                'max_clauses' => env('ES_DSL_MAX_CLAUSES'),
                'max_terms_values' => env('ES_DSL_MAX_TERMS_VALUES'),
                'max_total_terms_values' => env('ES_DSL_MAX_TOTAL_TERMS_VALUES'),
                'max_dsl_bytes' => env('ES_DSL_MAX_BYTES'),
            ],
        ],
    ],
];
