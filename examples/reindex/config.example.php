<?php

declare(strict_types=1);

/**
 * 宿主侧日更重建配置示例（复制到 config/elasticsearch_reindex.php 后按环境调整）。
 * 本文件不参与 Composer autoload。
 */
return [
    'alias' => 'products',
    'index_prefix' => 'products_',
    'lock_key' => 'es:reindex:products',
    'lock_ttl_seconds' => 21600,
    'mysql_chunk_size' => 2000,
    'es_bulk_size' => 800,
    'id_range_span' => 50000,
    'workers_hint' => 6,
    'keep_n' => 2,
    /** 等待全部 chunk 完成的上限与轮询间隔（必须有超时，否则 worker 会被永久占住） */
    'wait_timeout_seconds' => 18000,
    'wait_poll_ms' => 2000,
    'count_tolerance_ratio' => 0.0,
    'schedule_cron' => '0 2 * * *',
    /** 灌数期临时 settings */
    'build_settings' => [
        'number_of_replicas' => 0,
        'refresh_interval' => '-1',
    ],
    /** 灌数结束后恢复（按集群实际副本数修改） */
    'live_settings' => [
        'number_of_replicas' => 1,
        'refresh_interval' => '1s',
    ],
];
