<?php

declare(strict_types=1);

// 仅汇总离线样本，运行它不需要 Composer、集群或缓存服务。
function checkSample(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function sampleFile(string $file): array
{
    checkSample(is_file($file) && is_readable($file), "Missing sample: {$file}");
    try {
        $sample = json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException("Invalid JSON in {$file}", previous: $e);
    }
    checkSample(is_array($sample) && !array_is_list($sample), "Expected an object in {$file}");
    return $sample;
}

function sampleValue(array $row, string $key, bool $count = false): int|float
{
    $value = $row[$key] ?? null;
    checkSample($count ? is_int($value) && $value > 0
        : (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0,
        "Invalid or missing sample value: {$key}");
    return $value;
}

checkSample($argc === 2 || $argc === 3, 'Usage: php scripts/report-performance.php CURRENT [PREVIOUS]');
$dir = $argv[1];
$nested = sampleFile("{$dir}/nested.json");
$base = sampleFile("{$dir}/baseline.json");
$aliases = sampleFile("{$dir}/aliases.json");
$pages = sampleFile("{$dir}/pagination.json");
$env = [];
foreach (['server', 'sdk', 'php', 'laravel'] as $key) {
    $value = $aliases[$key] ?? null;
    checkSample(is_string($value) && preg_match('/^v?\d+\.\d+\.\d+[-+.a-zA-Z0-9]*$/D', $value), "Invalid {$key} version.");
    $env[$key] = $value;
}
foreach ([$nested, $base, $pages] as $sample) {
    checkSample(($sample['server'] ?? null) === $env['server'] && ($sample['sdk'] ?? null) === $env['sdk'],
        'Mixed Elasticsearch or SDK versions.');
}
checkSample(($base['php'] ?? null) === $env['php'] && in_array((int) $env['server'], [7, 8, 9], true)
    && (int) $env['sdk'] === (int) $env['server'], 'Inconsistent PHP or SDK major version.');

$sizes = $aliases['sizes'] ?? [];
checkSample(is_array($sizes) && array_is_list($sizes) && $sizes
    && array_filter($sizes, static fn ($n) => is_int($n) && $n > 0) === $sizes, 'Invalid alias sizes.');
$width = max($sizes);
$scale = [
    'dsl_sizes' => [10, 100, 500, 1000], 'cache_rows' => [10, 100, 1000],
    'nested_build' => sampleValue($nested['median_samples'] ?? [], 'build', true),
    'nested_search' => sampleValue($nested['median_samples'] ?? [], 'search', true),
    'baseline_samples' => sampleValue($base, 'samples', true),
    'warmup' => sampleValue($base, 'warmup', true), 'source_fields' => sampleValue($base, 'source_fields', true),
    'alias_sizes' => $sizes, 'alias_hits' => sampleValue($aliases, 'hit_samples', true),
    'alias_mutations' => sampleValue($aliases, 'mutation_samples', true),
    'documents' => sampleValue($pages['write'] ?? [], 'documents', true),
    'batch_and_page_size' => sampleValue($pages, 'batch_and_page_size', true),
];
$metrics = $labels = [];
$add = static function (string $key, string $label, int|float $value) use (&$metrics, &$labels): void {
    $metrics[$key] = $value;
    $labels[$key] = $label;
};

// 两套 DSL 探针应测量相同的请求。展开组可能被 ES 拒绝，不能把它计为零耗时。
foreach ($scale['dsl_sizes'] as $n) {
    foreach (['expanded', 'merged', 'explicit'] as $mode) {
        $case = $nested['cases'][$n][$mode] ?? [];
        $dsl = $base['dsl'][$n][$mode] ?? [];
        checkSample(sampleValue($case, 'bytes', true) === ($dsl['bytes'] ?? null)
            && ($case['nested'] ?? null) === ($mode === 'expanded' ? $n : 1)
            && $case['nested'] === ($dsl['nested'] ?? null), "Inconsistent DSL shape for {$n} {$mode}.");
        if (($case['rejection'] ?? null) === 'too_many_clauses' && $mode === 'expanded') {
            sampleValue($case, 'clause_limit', true);
        } else {
            checkSample(!isset($case['rejection']) && !isset($case['clause_limit']), "Unexpected rejection for {$n} {$mode}.");
            sampleValue($case, 'search_ms');
        }
    }
}
$limit = $nested['cases'][1000]['expanded']['clause_limit'] ?? null;
$metrics['expanded_nested'] = $base['dsl'][1000]['expanded']['nested'];
$metrics['merged_nested'] = $base['dsl'][1000]['merged']['nested'];
$add('expanded_bytes', '展开 DSL（B）', $base['dsl'][1000]['expanded']['bytes']);
$add('merged_bytes', '合并 DSL（B）', $base['dsl'][1000]['merged']['bytes']);
$add('merged_build_p95_ms', '合并构建 P95（ms）', sampleValue($base['dsl'][1000]['merged'], 'p95_ms'));
$add('merged_search_p50_ms', '合并搜索 P50（ms）', sampleValue($nested['cases'][1000]['merged'], 'search_ms'));
foreach (['array' => 'ArrayStore', 'redis' => 'Redis'] as $name => $label) {
    foreach ($scale['cache_rows'] as $rows) {
        $hit = $base['cache'][$name][$rows] ?? [];
        checkSample(($hit['payload_rows'] ?? null) === $rows && ($hit['extra_searches'] ?? null) === 0,
            "Invalid {$name} cache hits for {$rows} rows.");
    }
    $add("{$name}_hit_p95_ms", "{$label} 命中 P95（ms）", sampleValue($base['cache'][$name][1000], 'p95_ms'));
}
foreach (['redis' => 'Redis', 'file' => 'FileStore'] as $store => $label) {
    foreach ($sizes as $size) {
        foreach (['reuse', 'fresh', 'pending', 'disabled', 'cold', 'evicted', 'after_write', 'switch'] as $phase) {
            $row = $aliases['stores'][$store][$size][$phase] ?? [];
            $hot = in_array($phase, ['reuse', 'fresh', 'pending'], true);
            $samples = $hot ? $scale['alias_hits'] : $scale['alias_mutations'];
            checkSample(($row['samples'] ?? null) === $samples && ($row['stale'] ?? null) === 0
                && ($row['hits'] ?? null) === ($hot ? $samples : 0) && ($row['searches'] ?? null) === ($hot ? 0 : $samples),
                "Invalid alias samples for {$store} {$size} {$phase}.");
        }
    }
    $reuse = $aliases['stores'][$store][$width]['reuse'];
    $add("{$store}_alias_p95_ms", "{$label} 别名热读 P95（ms）", sampleValue($reuse, 'p95_ms'));
}
$documents = $scale['documents'];
$batch = $scale['batch_and_page_size'];
$requests = (int) ceil($documents / $batch);
checkSample(($pages['strict'] ?? null) === true && ($pages['pit']['documents'] ?? null) === $documents
    && ($pages['write']['requests']['bulk'] ?? null) === $requests && ($pages['pit']['requests']['search'] ?? null) === $requests
    && ($pages['pit']['requests']['openPointInTime'] ?? null) === 1 && ($pages['pit']['requests']['closePointInTime'] ?? null) === 1,
    'Incomplete Bulk or strict PIT run.');
foreach (['write' => 'Bulk', 'pit' => 'PIT'] as $phase => $label) {
    $add("{$phase}_p95_ms", "{$label} 请求 P95（ms）", sampleValue($pages[$phase], 'p95_ms'));
    $add("{$phase}_docs_per_second", "{$label} 吞吐（文档/秒）", sampleValue($pages[$phase], 'docs_per_second'));
    $add("{$phase}_peak_bytes", "{$label} PHP 峰值（MiB）", sampleValue($pages[$phase], 'peak_bytes', true));
}

$report = [
    'schema' => 1, 'github_sha' => getenv('GITHUB_SHA') ?: 'local', 'generated_at' => gmdate('c'),
    'environment' => $env, 'scale' => $scale, 'metrics' => $metrics,
];
if ($limit !== null) {
    $report['expanded_clause_limit'] = $limit;
}
if (isset($argv[2])) {
    $previous = sampleFile($argv[2] . '/report.json');
    if (($previous['schema'] ?? null) !== $report['schema'] || ($previous['environment'] ?? null) !== $env
        || ($previous['scale'] ?? null) !== $scale) {
        $report['comparison_skipped'] = '报告格式、运行环境或样本规模不同，已跳过对比。';
    } else {
        $report['previous_sha'] = $previous['github_sha'] ?? throw new RuntimeException('Missing previous commit.');
        foreach ($metrics as $key => $value) {
            $before = sampleValue($previous['metrics'] ?? [], $key);
            $report['change_percent'][$key] = $before > 0 ? round(100 * ($value / $before - 1), 2) : null;
        }
    }
}
$json = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
checkSample(file_put_contents("{$dir}/report.json", $json, LOCK_EX) === strlen($json), 'Could not save report.json.');

echo "### ES {$env['server']} · SDK {$env['sdk']} · PHP {$env['php']} · Laravel {$env['laravel']}\n\n";
echo "1,000 个候选（nested 1,000 → 1），缓存 1,000 行，别名覆盖 {$width} 个索引。";
echo '共 ' . number_format($documents) . ' 条文档，每批 ' . number_format($batch) . " 条。\n\n";
if ($limit !== null) {
    echo "展开查询超过 ES 子句上限（{$limit}）。\n\n";
}
if (isset($report['comparison_skipped'])) {
    echo $report['comparison_skipped'] . "\n\n";
}
echo "| 指标 | 本次 | 相对上次 |\n|:---|---:|---:|\n";
foreach ($labels as $key => $label) {
    $value = $metrics[$key];
    $current = match (true) {
        str_ends_with($key, '_peak_bytes') => number_format($value / 1048576, 2),
        str_ends_with($key, '_ms') => number_format($value, 4),
        default => number_format($value, is_float($value) ? 1 : 0),
    };
    $change = isset($report['change_percent'][$key]) ? sprintf('%+.2f%%', $report['change_percent'][$key]) : '—';
    echo "| {$label} | {$current} | {$change} |\n";
}
