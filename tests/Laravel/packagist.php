<?php

declare(strict_types=1);

require_once __DIR__ . '/releases.php';

// 仅用于显式指定的 Packagist 检查。GitHub 的公开标签不能替代 Packagist 的版本记录。
const PUBLIC_PACKAGE = 'lowell/laravel-es-query-builder';

final class PackagistSyncPending extends RuntimeException
{
}

function checkReleaseCommit(string $tag, string $commit): void
{
    // 新标签的提交来自 GitHub。已纳入升级回归的版本还需匹配历史记录。
    $expected = RELEASE_COMMITS[substr($tag, 1)] ?? null;
    if ($expected !== null && $expected !== $commit) {
        throw new RuntimeException("GitHub tag $tag no longer matches the pinned release commit $expected.");
    }
}

function checkPackageOrigin(array $package, string $tag, string $commit): void
{
    foreach (['source', 'dist'] as $key) {
        if (($package[$key]['reference'] ?? null) !== $commit) {
            throw new PackagistSyncPending("Packagist $key commit mismatch for $tag, expected $commit.");
        }
    }
    if (($package['name'] ?? null) !== PUBLIC_PACKAGE
        || ($package['source']['type'] ?? null) !== 'git'
        || ($package['source']['url'] ?? null) !== 'https://github.com/lowelllab/LarEsPoolQuery.git'
        || ($package['dist']['type'] ?? null) !== 'zip'
        || ($package['dist']['url'] ?? null) !== "https://api.github.com/repos/lowelllab/LarEsPoolQuery/zipball/$commit") {
        throw new RuntimeException("Unexpected package name, Git source or dist archive for $tag.");
    }
}

function checkPublishedVersion(int $status, string $body, string $tag, string $commit): void
{
    if ($status === 404) {
        throw new PackagistSyncPending("Package not listed on Packagist (404) for $tag.");
    }
    if ($status === 0 || $status === 429 || $status >= 500) {
        throw new PackagistSyncPending("Packagist metadata unavailable (HTTP $status).");
    }
    if ($status !== 200) {
        throw new RuntimeException("Packagist metadata unavailable (HTTP $status).");
    }
    $metadata = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($metadata['packages'] ?? null)) {
        throw new RuntimeException('Invalid public package metadata.');
    }
    $versions = $metadata['packages'][PUBLIC_PACKAGE] ?? [];
    if (!is_array($versions) || !array_is_list($versions)) {
        throw new RuntimeException('Invalid public package metadata.');
    }
    $version = [];
    $match = null;
    foreach ($versions as $row) {
        if (!is_array($row)) {
            throw new RuntimeException('Invalid public package version.');
        }
        // P2 的压缩记录只包含相对前一版本的顶层变化，__unset 表示删除字段。
        if (($metadata['minified'] ?? null) === 'composer/2.0') {
            $version = array_filter(array_replace($version, $row), static fn ($value) => $value !== '__unset');
        } else {
            $version = $row;
        }
        if (in_array($version['version'] ?? null, [$tag, substr($tag, 1)], true)) {
            if ($match !== null) {
                throw new RuntimeException("Ambiguous Packagist release for $tag.");
            }
            $match = $version;
        }
    }
    if ($match === null) {
        throw new PackagistSyncPending("Packagist has not indexed $tag.");
    }
    checkPackageOrigin($match, $tag, $commit);
}

function waitForPublishedVersion(string $tag, string $commit, int $seconds, callable $fetch, callable $pause, callable $now): void
{
    // 0 只检查一次。等待预算涵盖请求耗时，末次请求也不能无限延长等待。
    $deadline = $now() + $seconds * 1000;
    $remaining = $seconds === 0 ? 20000 : $seconds * 1000;
    do {
        try {
            [$status, $body] = $fetch(min(20000, $remaining));
            checkPublishedVersion($status, $body, $tag, $commit);
            return;
        } catch (PackagistSyncPending $error) {
            $remaining = $deadline - $now();
            if ($remaining <= 1000) {
                break;
            }
            $pause(min(15000, $remaining - 1000), $error->getMessage());
        }
    } while (($remaining = $deadline - $now()) > 0);

    throw new RuntimeException("Packagist check failed (wait budget {$seconds}s). " . $error->getMessage());
}

function fetchPublicMetadata(int $timeoutMs): array
{
    $curl = curl_init('https://repo.packagist.org/p2/' . PUBLIC_PACKAGE . '.json');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_USERAGENT => 'LarEsPoolQuery distribution check (+https://github.com/lowelllab/LarEsPoolQuery)',
    ]);
    $response = curl_exec($curl);
    return [$response === false ? 0 : curl_getinfo($curl, CURLINFO_HTTP_CODE), (string) $response];
}

function publicPackageRecord(array $metadata): array
{
    $records = array_values(array_filter($metadata['packages'] ?? [],
        static fn ($package) => ($package['name'] ?? null) === PUBLIC_PACKAGE));
    if (count($records) !== 1) {
        throw new RuntimeException('Expected exactly one package record.');
    }
    return $records[0];
}

function checkPublicInstall(array $host, array $lock, array $installed, string $tag, string $commit): void
{
    $package = publicPackageRecord($lock);
    $actual = publicPackageRecord($installed);
    checkPackageOrigin($package, $tag, $commit);
    if (array_key_exists('repositories', $host) || ($host['require'][PUBLIC_PACKAGE] ?? null) !== $tag
        || !in_array($package['version'] ?? null, [$tag, substr($tag, 1)], true)
        || ($actual['installation-source'] ?? null) !== 'dist'
        || ($actual['version'] ?? null) !== $package['version']
        || ($actual['source'] ?? null) !== $package['source']
        || ($actual['dist'] ?? null) !== $package['dist']) {
        throw new RuntimeException('Expected the tagged GitHub archive installed via Packagist without a repository override.');
    }
}

// 离线夹具只调用上述纯校验函数，不运行在线检查。
if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
try {
    if ($argc !== 4 || !preg_match('/^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $argv[2])
        || !preg_match('/^[a-f0-9]{40}$/D', $argv[3])) {
        throw new InvalidArgumentException('Expected a mode, a stable release tag and a Git commit.');
    }
    [, $mode, $tag, $commit] = $argv;
    checkReleaseCommit($tag, $commit);
    if ($mode === 'metadata') {
        $wait = getenv('ES_PACKAGIST_WAIT_SECONDS');
        if ($wait !== false && (!preg_match('/^(0|[1-9][0-9]{0,2})$/D', $wait) || (int) $wait > 600)) {
            throw new InvalidArgumentException('ES_PACKAGIST_WAIT_SECONDS must be an integer between 0 and 600.');
        }
        waitForPublishedVersion($tag, $commit, (int) $wait, 'fetchPublicMetadata',
            static function (int $delayMs, string $message): void {
                fwrite(STDERR, "$message Retrying in {$delayMs}ms.\n");
                usleep($delayMs * 1000);
            },
            static fn () => (int) (hrtime(true) / 1000000));
        echo "Packagist source and dist match $tag ($commit).\n";
    } elseif ($mode === 'installed') {
        $read = static fn ($file) => json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        checkPublicInstall($read('composer.json'), $read('composer.lock'), $read('vendor/composer/installed.json'), $tag, $commit);
        echo "Verified Packagist distribution for $tag ($commit).\n";
    } else {
        throw new InvalidArgumentException('Unknown Packagist check.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . " No GitHub VCS fallback.\n");
    exit(1);
}
