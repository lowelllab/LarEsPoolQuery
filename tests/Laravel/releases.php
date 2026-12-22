<?php

declare(strict_types=1);

// 当前 ZIP 构建版本。与下方升级基线分开，避免 Composer 继续使用基线代码。
const CANDIDATE_VERSION = '2.1.0';
const RELEASE_COMMITS = [
    '1.0.0' => '26d4e221d785438653ffd1120a19d8134fb17006',
    '2.0.0' => 'a1dfb7cc08af924534b79cbd7d43b04a14e2b100',
];
