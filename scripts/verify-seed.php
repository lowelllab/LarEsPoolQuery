<?php

require __DIR__ . '/load-env.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use Lowell\EsQueryBuilder\Client\EsClientFactory;

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_DATABASE')),
    getenv('DB_USERNAME'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

echo "MySQL esqb_product: ", $pdo->query('SELECT COUNT(*) FROM esqb_product')->fetchColumn(), "\n";
echo "MySQL esqb_product_param: ", $pdo->query('SELECT COUNT(*) FROM esqb_product_param')->fetchColumn(), "\n";

$client = EsClientFactory::fromConfig([
    'hosts' => [getenv('ES_HOSTS')],
    'username' => getenv('ES_USERNAME'),
    'password' => getenv('ES_PASSWORD'),
    'ssl_verification' => false,
]);
$index = getenv('ES_DEFAULT_INDEX') ?: 'lowell_esqb_e2e_product';
$count = $client->count(['index' => $index, 'body' => ['query' => ['match_all' => (object) []]]]);
echo "ES {$index} docs: ", ($count['count'] ?? '?'), "\n";
