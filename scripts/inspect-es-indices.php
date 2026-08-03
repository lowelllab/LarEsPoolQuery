<?php

$path = dirname(__DIR__) . '/.env.testing';
foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    putenv(trim($k) . '=' . trim($v, " \t\"'"));
}

require dirname(__DIR__) . '/vendor/autoload.php';

use Lowell\EsQueryBuilder\Client\EsClientFactory;

$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => false,
]);

$raw = $client->raw();
$cat = $raw->cat()->indices(['format' => 'json'])->asArray();
echo "=== INDICES ===\n";
foreach ($cat as $row) {
    echo ($row['index'] ?? '?'), "\t", ($row['docs.count'] ?? '?'), "\t", ($row['store.size'] ?? '?'), "\n";
}
