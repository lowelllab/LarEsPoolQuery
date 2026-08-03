<?php

/**
 * Seed MySQL + sync ES + run MysqlToEsE2eTest, then verify examples/ against the same data.
 *
 * Usage: php scripts/e2e-seed-and-test.php
 */

declare(strict_types=1);

require __DIR__ . '/load-env.php';

$phpunit = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'phpunit';
$test = 'tests/Integration/MysqlToEsE2eTest.php';

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phpunit) . ' ' . escapeshellarg($test) . ' --colors=never', $code);
if ($code !== 0) {
    exit($code);
}

// examples/ 不进 PHPUnit，用独立脚本覆盖 ProductDocument + QueryRecipes
$examplesCheck = __DIR__ . DIRECTORY_SEPARATOR . 'e2e-examples-check.php';
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($examplesCheck), $examplesCode);
exit($examplesCode);
