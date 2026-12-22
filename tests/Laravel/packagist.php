<?php

declare(strict_types=1);

// 仅用于显式指定的 Packagist 检查。GitHub 的公开标签不能替代 Packagist 的版本记录。
const PUBLIC_PACKAGE = 'lowell/laravel-es-query-builder';

function checkPublishedVersion(int $status, string $body, string $tag): void
{
    if ($status === 404) {
        throw new RuntimeException('Package not listed on Packagist (404). No GitHub VCS fallback.');
    }
    if ($status !== 200) {
        throw new RuntimeException("Packagist metadata unavailable (HTTP $status).");
    }
    $versions = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['packages'][PUBLIC_PACKAGE] ?? [];
    foreach ($versions as $version) {
        if (in_array($version['version'] ?? null, [$tag, substr($tag, 1)], true)) {
            return;
        }
    }
    throw new RuntimeException("Packagist has not indexed $tag. No GitHub VCS fallback.");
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
    if (array_key_exists('repositories', $host) || ($host['require'][PUBLIC_PACKAGE] ?? null) !== $tag
        || !in_array($package['version'] ?? null, [$tag, substr($tag, 1)], true)
        || ($package['source']['type'] ?? null) !== 'git'
        || ($package['source']['url'] ?? null) !== 'https://github.com/lowelllab/LarEsPoolQuery.git'
        || ($package['source']['reference'] ?? null) !== $commit
        || ($package['dist']['type'] ?? null) !== 'zip'
        || ($package['dist']['url'] ?? null) !== "https://api.github.com/repos/lowelllab/LarEsPoolQuery/zipball/$commit"
        || ($package['dist']['reference'] ?? null) !== $commit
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
    if ($argc !== 4 || !preg_match('/^[a-f0-9]{40}$/D', $argv[3])) {
        throw new InvalidArgumentException('Expected a mode, a release tag and a Git commit.');
    }
    [, $mode, $tag, $commit] = $argv;
    if ($mode === 'metadata') {
        $curl = curl_init('https://repo.packagist.org/p2/' . PUBLIC_PACKAGE . '.json');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'LarEsPoolQuery distribution check (+https://github.com/lowelllab/LarEsPoolQuery)',
        ]);
        $response = curl_exec($curl);
        checkPublishedVersion(curl_getinfo($curl, CURLINFO_HTTP_CODE), (string) $response, $tag);
    } elseif ($mode === 'installed') {
        $read = static fn ($file) => json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        checkPublicInstall($read('composer.json'), $read('composer.lock'), $read('vendor/composer/installed.json'), $tag, $commit);
        echo "Verified Packagist distribution for $tag ($commit).\n";
    } else {
        throw new InvalidArgumentException('Unknown Packagist check.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
