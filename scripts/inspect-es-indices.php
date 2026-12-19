<?php

require __DIR__ . '/load-env.php';

require dirname(__DIR__) . '/vendor/autoload.php';

use Lowell\EsQueryBuilder\Client\EsClientFactory;

$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
    'username' => getenv('ES_USERNAME') ?: 'elastic',
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => false,
]);

$raw = $client->raw();
$cat = $raw->cat()->indices(['format' => 'json']);
$cat = is_array($cat) ? $cat : $cat->asArray();
echo "=== INDICES ===\n";
foreach ($cat as $row) {
    echo ($row['index'] ?? '?'), "\t", ($row['docs.count'] ?? '?'), "\t", ($row['store.size'] ?? '?'), "\n";
}
