<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Lowell\EsQueryBuilder\Advanced\Capabilities;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Advanced\QueryLanguages;
use Lowell\EsQueryBuilder\Advanced\VectorSearch;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Client\PsrHttpClientFactory;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;

require dirname(__DIR__) . '/vendor/autoload.php';

// 在不安装 Testbench / Laravel Framework 的环境中验证生产依赖，不连接集群。
if (InstalledVersions::isInstalled('laravel/framework') || InstalledVersions::isInstalled('orchestra/testbench')) {
    throw new RuntimeException('This check needs a minimal Illuminate installation without Laravel or Testbench.');
}
$version = InstalledVersions::getPrettyVersion('elasticsearch/elasticsearch');
$major = (int) InstalledVersions::getVersion('elasticsearch/elasticsearch');
$client = EsClientFactory::fromConfig([
    'hosts' => ['http://127.0.0.1:9200'],
    'node_pool' => ['resurrect' => true, 'sniff_interval' => $major >= 8 ? 60 : 0],
]);
if (EsClientFactory::sdkMajor($client) !== $major
    || get_class(EsClientFactory::wrap($client->raw())) !== get_class($client)) {
    throw new RuntimeException("Unexpected adapter for elasticsearch-php {$version}");
}
if ($major >= 8) {
    PsrHttpClientFactory::make(true);
    PsrHttpClientFactory::make(false, 2.0);
}
new DocumentManager($client);
new BulkManager($client);
new IndexManager($client);
new AliasManager($client);
$capabilities = new Capabilities($client);
new PointInTime($client, $capabilities);
new QueryLanguages($client, $capabilities);
new VectorSearch($client, $capabilities);
printf("Runtime OK: elasticsearch-php %s, %s\n", $version, get_class($client));
