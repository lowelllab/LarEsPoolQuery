<?php

declare(strict_types=1);

require __DIR__ . '/../tests/Laravel/packagist.php';

function expectRejection(callable $check, string $reason = ''): void
{
    try {
        $check();
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), $reason)) {
            throw $error;
        }
        return;
    }
    throw new RuntimeException('The invalid Packagist fixture was accepted.');
}

foreach (RELEASE_COMMITS as $version => $pinned) {
    checkReleaseCommit("v$version", $pinned);
    expectRejection(fn () => checkReleaseCommit("v$version", str_repeat('0', 40)), 'pinned');
}

$tag = 'v99.123.456'; // 下一个发布标签还没有写入升级基线。
$commit = str_repeat('a', 40);
checkReleaseCommit($tag, $commit);

$host = ['require' => [PUBLIC_PACKAGE => $tag]];
$package = [
    'name' => PUBLIC_PACKAGE,
    'version' => $tag,
    'source' => ['type' => 'git', 'url' => 'https://github.com/lowelllab/LarEsPoolQuery.git', 'reference' => $commit],
    'dist' => [
        'type' => 'zip', 'reference' => $commit,
        'url' => "https://api.github.com/repos/lowelllab/LarEsPoolQuery/zipball/$commit",
    ],
];
$p2 = static fn (array $rows, bool $minified = false) => json_encode([
    'minified' => $minified ? 'composer/2.0' : null, 'packages' => [PUBLIC_PACKAGE => $rows],
], JSON_THROW_ON_ERROR);
$metadata = $p2([$package]);
checkPublishedVersion(200, $metadata, $tag, $commit);
$newer = array_replace($package, ['version' => 'v100.0.0']);
$patch = ['version' => substr($tag, 1)];
checkPublishedVersion(200, $p2([$newer, $patch], true), $tag, $commit);
expectRejection(fn () => checkPublishedVersion(200, $p2([$newer, $patch]), $tag, $commit), 'commit mismatch');
expectRejection(fn () => checkPublishedVersion(200, $p2([$newer, $patch + ['dist' => '__unset']], true), $tag, $commit), 'commit mismatch');
expectRejection(fn () => checkPublishedVersion(200, $p2([$package, $package]), $tag, $commit), 'Ambiguous');
expectRejection(fn () => checkPublishedVersion(200, $metadata, 'v2.0.1', $commit), 'not indexed');
expectRejection(fn () => checkPublishedVersion(200, '{"packages":[]}', $tag, $commit), 'not indexed');
expectRejection(fn () => checkPublishedVersion(200, $p2([null]), $tag, $commit), 'Invalid');
$stale = $p2([array_replace_recursive($package, ['dist' => ['reference' => str_repeat('b', 40)]])]);

// 模拟网络耗时和延迟同步，无需访问公共源或实际休眠。
function simulateSync(array $responses, int $seconds, array $timeouts, string $tag, string $commit): void
{
    $now = 0;
    $fetch = static function (int $timeout) use (&$now, &$responses, &$timeouts): array {
        if ($timeout !== array_shift($timeouts)) {
            throw new LogicException('Unexpected metadata request or request timeout.');
        }
        $now += 500;
        return array_shift($responses);
    };
    $pause = static function (int $delay) use (&$now): void {
        $now += $delay;
    };
    $clock = static function () use (&$now): int {
        return $now;
    };
    try {
        waitForPublishedVersion($tag, $commit, $seconds, $fetch, $pause, $clock);
    } finally {
        if ($timeouts !== [] || $responses !== [] || ($seconds > 0 && $now > $seconds * 1000)) {
            throw new LogicException('Missing request or sync exceeded its budget.');
        }
    }
}
simulateSync([[404, ''], [503, ''], [200, $stale], [200, $metadata]], 60, [20000, 20000, 20000, 13500], $tag, $commit);
expectRejection(fn () => simulateSync([[404, '']], 0, [20000], $tag, $commit), '404');
expectRejection(fn () => simulateSync([[200, $stale], [200, $stale]], 5, [5000, 1000], $tag, $commit), 'dist commit mismatch');
expectRejection(fn () => simulateSync([[403, '']], 60, [20000], $tag, $commit), '403');

$lock = ['packages' => [$package]];
$installed = ['packages' => [$package + ['installation-source' => 'dist']]];
checkPublicInstall($host, $lock, $installed, $tag, $commit);
expectRejection(fn () => checkPublicInstall($host + ['repositories' => [['type' => 'git']]], $lock, $installed, $tag, $commit));
expectRejection(fn () => checkPublicInstall($host, $lock, $installed, $tag, str_repeat('b', 40)));
expectRejection(fn () => checkPublicInstall($host, $lock, ['packages' => [$package, $package]], $tag, $commit));
foreach ([
    ['installation-source' => 'source'],
    ['version' => 'v2.0.1'],
    ['source' => ['url' => 'https://example.invalid/other.git']],
    ['source' => ['reference' => str_repeat('b', 40)]],
    ['dist' => ['url' => 'file:///tmp/unrelated.zip']],
    ['dist' => ['reference' => str_repeat('b', 40)]],
] as $override) {
    $wrong = array_replace_recursive($installed, ['packages' => [$override]]);
    expectRejection(fn () => checkPublicInstall($host, $lock, $wrong, $tag, $commit));
    if (!isset($override['installation-source'])) {
        $wrongLock = array_replace_recursive($lock, ['packages' => [$override]]);
        expectRejection(fn () => checkPublicInstall($host, $wrongLock, $wrong, $tag, $commit));
        expectRejection(fn () => checkPublishedVersion(200, $p2($wrongLock['packages']), $tag, $commit));
    }
}
echo "Offline Packagist metadata and installation fixtures passed. No public install attempted.\n";
