<?php

declare(strict_types=1);

// 在独立宿主生成 Composer 清单，并在解析后核对实际安装来源。
const PACKAGE = 'lowell/laravel-es-query-builder';
const RELEASE_VERSION = '2.0.0';

function readJson(string $file): array
{
    return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
}

function packages(string $lock): array
{
    $packages = array_column(readJson($lock)['packages'], null, 'name');
    unset($packages[PACKAGE]);
    ksort($packages);

    return $packages;
}

[, $mode, $dir, $sdk, $laravel] = $argv;
$name = 'lowell-laravel-es-query-builder-' . RELEASE_VERSION . '.zip';
$zip = $dir . '/' . $name;
if (!is_file($zip) || is_link($zip) || !is_file($zip . '.sha256')
    || trim(file_get_contents($zip . '.sha256')) !== hash_file('sha256', $zip) . '  ' . $name
    || array_diff(scandir($dir), ['.', '..', $name, $name . '.sha256'])) {
    throw new RuntimeException('Expected a single release archive with matching SHA-256.');
}
if ($mode === 'prepare') {
    $host = $laravel === '12' ? readJson('../stable/composer.json') : [
        'name' => 'lowell/es-query-builder-laravel-host',
        'type' => 'project',
        'require' => ['laravel/framework' => '^13.0', 'elasticsearch/elasticsearch' => $sdk],
        'config' => ['allow-plugins' => false, 'platform' => ['php' => getenv('ES_TEST_PHP_VERSION') ?: PHP_VERSION]],
    ];
    $host['require'][PACKAGE] = RELEASE_VERSION;
    $host['repositories'] = [['type' => 'artifact', 'url' => $dir, 'only' => [PACKAGE]]];
    $host['extra']['expected-reference'] = 'local';
    $json = json_encode($host, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents('composer.json', $json . PHP_EOL) === false) {
        throw new RuntimeException('Cannot write the release manifest.');
    }
    exit(0);
}

require 'vendor/autoload.php';
$package = array_column(readJson('composer.lock')['packages'], null, 'name')[PACKAGE];
$installed = array_column(readJson('vendor/composer/installed.json')['packages'], null, 'name')[PACKAGE];
if ($mode !== 'verify' || $package['version'] !== RELEASE_VERSION || isset($package['source'])
    || $package['dist']['type'] !== 'zip' || $package['dist']['url'] !== $zip
    || $package['dist']['shasum'] !== sha1_file($zip)
    || $installed['dist'] !== $package['dist'] || $installed['installation-source'] !== 'dist'
    || Composer\InstalledVersions::getPrettyVersion(PACKAGE) !== RELEASE_VERSION
    || !str_starts_with(ltrim(Composer\InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch'), 'v'), rtrim($sdk, '*'))
    || (int) Illuminate\Foundation\Application::VERSION !== (int) $laravel) {
    throw new RuntimeException('Unexpected release version, source, Laravel or SDK.');
}
if ($laravel === '12' && packages('../stable/composer.lock') !== packages('composer.lock')) {
    throw new RuntimeException('The upgrade changed unrelated locked packages.');
}
printf("Verified Composer artifact %s (%s).\n", RELEASE_VERSION, hash_file('sha256', $zip));
