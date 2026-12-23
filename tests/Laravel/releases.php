<?php

declare(strict_types=1);

// 当前 ZIP 构建版本。与下方升级基线分开，避免 Composer 继续使用基线代码。
const CANDIDATE_VERSION = '2.2.0';
const RELEASE_COMMITS = [
    '1.0.0' => '26d4e221d785438653ffd1120a19d8134fb17006',
    '2.0.0' => 'a1dfb7cc08af924534b79cbd7d43b04a14e2b100',
    '2.1.0' => 'fb1464abbf79fdb417b4e1e7a0d86e4d81edd12b',
];

// 安装与实测共享基线。保留既有的 v1、v2 宿主目录和 Laravel 13 全新安装目录。
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!in_array($argv[1] ?? null, ['12', '13'], true)) {
        throw new InvalidArgumentException('Expected Laravel 12 or 13.');
    }
    foreach (RELEASE_COMMITS as $version => $commit) {
        if ($argv[1] === '13' && version_compare($version, '2.1.0', '<')) {
            continue;
        }
        $path = match ($version) {
            '1.0.0' => '.',
            '2.0.0' => 'from-v2',
            default => 'from-v' . $version,
        };
        echo "$path $version $commit\n";
    }
}
