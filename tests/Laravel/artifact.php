<?php

declare(strict_types=1);

// 在独立宿主生成 Composer 清单，并在解析后核对实际安装来源。
require __DIR__ . '/releases.php';
const PACKAGE = 'lowell/laravel-es-query-builder';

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
$name = 'lowell-laravel-es-query-builder-' . CANDIDATE_VERSION . '.zip';
$zip = $dir . '/' . $name;
if (!is_file($zip) || is_link($zip) || !is_file($zip . '.sha256')
    || trim(file_get_contents($zip . '.sha256')) !== hash_file('sha256', $zip) . '  ' . $name
    || array_diff(scandir($dir), ['.', '..', $name, $name . '.sha256'])) {
    throw new RuntimeException('Expected a single release archive with matching SHA-256.');
}
if ($mode === 'prepare') {
    $host = is_file('../stable/composer.json') ? readJson('../stable/composer.json') : [
        'name' => 'lowell/es-query-builder-laravel-host',
        'type' => 'project',
        'require' => ['laravel/framework' => '^13.0', 'elasticsearch/elasticsearch' => $sdk],
        'config' => ['allow-plugins' => false, 'platform' => ['php' => getenv('ES_TEST_PHP_VERSION') ?: PHP_VERSION]],
    ];
    $host['require'][PACKAGE] = CANDIDATE_VERSION;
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
if ($mode !== 'verify' || $package['version'] !== CANDIDATE_VERSION || isset($package['source'])
    || $package['dist']['type'] !== 'zip' || $package['dist']['url'] !== $zip
    || $package['dist']['shasum'] !== sha1_file($zip)
    || $installed['dist'] !== $package['dist'] || $installed['installation-source'] !== 'dist'
    || Composer\InstalledVersions::getPrettyVersion(PACKAGE) !== CANDIDATE_VERSION
    || !str_starts_with(ltrim(Composer\InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch'), 'v'), rtrim($sdk, '*'))
    || (int) Illuminate\Foundation\Application::VERSION !== (int) $laravel) {
    throw new RuntimeException('Unexpected release version, source, Laravel or SDK.');
}
if (is_dir('../stable') && packages('../stable/composer.lock') !== packages('composer.lock')) {
    throw new RuntimeException('The upgrade changed unrelated locked packages.');
}
// 不只比较锁文件。旧版 vendor 中残留的文件或错误来源也会影响运行时行为。
$installedPath = getcwd() . '/vendor/' . PACKAGE;
$archive = new ZipArchive();
if ($archive->open($zip, ZipArchive::RDONLY) !== true || is_link($installedPath)
    || realpath(Composer\InstalledVersions::getInstallPath(PACKAGE)) !== $installedPath) {
    throw new RuntimeException('Could not verify the installed artifact.');
}
$prefix = basename($name, '.zip') . '/';
$expected = [];
for ($i = 0; $i < $archive->numFiles; ++$i) {
    $entry = $archive->getNameIndex($i);
    if (!str_starts_with($entry, $prefix)) {
        throw new RuntimeException('Unexpected archive prefix.');
    }
    if (!str_ends_with($entry, '/')) {
        $expected[substr($entry, strlen($prefix))] = hash('sha256', $archive->getFromIndex($i));
    }
}
$archive->close();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($installedPath, FilesystemIterator::SKIP_DOTS)) as $file) {
    $relative = substr($file->getPathname(), strlen($installedPath) + 1);
    if ($file->isLink() || ($expected[$relative] ?? null) !== hash_file('sha256', $file->getPathname())) {
        throw new RuntimeException('Unexpected installed file: ' . $relative);
    }
    unset($expected[$relative]);
}
if ($expected) {
    throw new RuntimeException('Some ZIP entries were not installed.');
}
printf("Verified Composer artifact %s (%s).\n", CANDIDATE_VERSION, hash_file('sha256', $zip));
