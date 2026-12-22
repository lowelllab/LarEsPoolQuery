<?php

declare(strict_types=1);

require __DIR__ . '/../tests/Laravel/packagist.php';

function expectRejection(callable $check): void
{
    try {
        $check();
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException('The invalid Packagist fixture was accepted.');
}

$tag = 'v2.0.0';
$commit = str_repeat('a', 40);
$metadata = json_encode(['packages' => [PUBLIC_PACKAGE => [['version' => '2.0.0']]]], JSON_THROW_ON_ERROR);
checkPublishedVersion(200, $metadata, $tag);
expectRejection(fn () => checkPublishedVersion(404, '', $tag));
expectRejection(fn () => checkPublishedVersion(503, $metadata, $tag));
expectRejection(fn () => checkPublishedVersion(200, $metadata, 'v2.0.1'));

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
    ['dist' => ['url' => 'file:///tmp/unrelated.zip']],
    ['dist' => ['reference' => str_repeat('b', 40)]],
] as $override) {
    $wrong = array_replace_recursive($installed, ['packages' => [$override]]);
    expectRejection(fn () => checkPublicInstall($host, $lock, $wrong, $tag, $commit));
}
echo "Offline Packagist metadata and installation fixtures passed. No public install attempted.\n";
