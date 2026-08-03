<?php

$root = dirname(__DIR__);
$plan = $root . '/spec/feature_20260802_F001_composer-package-hardening/spec-plan.md';
if (is_file($plan)) {
    $s = file_get_contents($plan);
    $s = str_replace('- [ ]', '- [x]', $s);
    file_put_contents($plan, $s);
    echo "plan checked\n";
}

$src = $root . '/spec/feature_20260802_F001_composer-package-hardening';
$dstDir = $root . '/spec/archive';
$dst = $dstDir . '/feature_20260802_F001_composer-package-hardening';
if (!is_dir($dstDir)) {
    mkdir($dstDir, 0777, true);
}
if (is_dir($src) && !is_dir($dst)) {
    rename($src, $dst);
    echo "archived to spec/archive/\n";
} elseif (is_dir($dst)) {
    echo "already archived\n";
} else {
    echo "feature dir missing\n";
}

$index = $root . '/spec/global/index.md';
$idx = file_get_contents($index);
if (!str_contains($idx, '20260802_F001')) {
    $row = "| 20260802_F001 | composer-package-hardening | archived | `spec/archive/feature_20260802_F001_composer-package-hardening/` | 2026-08-02 |\n";
    $idx = str_replace("| （空） | — | — | — | — |\n", $row, $idx);
    $idx = preg_replace('/\*最后更新:.*\*/', '*最后更新: 2026-08-02 — F001 归档*', $idx);
    file_put_contents($index, $idx);
    echo "index updated\n";
}

$srcPhp = file_get_contents($root . '/src/EsQueryBuilderIntegrated.php');
foreach (['function get1(', 'function whereNested1('] as $needle) {
    if (str_contains($srcPhp, $needle)) {
        fwrite(STDERR, "still present: {$needle}\n");
        exit(1);
    }
}
echo "dead methods gone\n";
