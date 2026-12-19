<?php

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Client\Elasticsearch7Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Tests\TestCase;

class EsConnectivityTest extends TestCase
{
    public function test_can_connect_to_local_docker_elasticsearch(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing to run integration tests.');
        }

        $client = EsClientFactory::fromConfig([
            'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
            'username' => getenv('ES_USERNAME') ?: 'elastic',
            'password' => getenv('ES_PASSWORD'),
            'ssl_verification' => false,
        ]);

        $info = $client->info();
        $this->assertArrayHasKey('version', $info);
        $this->assertNotEmpty($info['version']['number'] ?? null);

        $raw = $client->raw();
        $sdkVersion = $raw::VERSION;
        $expectedAdapter = match ((int) $sdkVersion) {
            7 => Elasticsearch7Adapter::class,
            8 => Elasticsearch8Adapter::class,
            9 => Elasticsearch9Adapter::class,
            default => $this->fail("Unexpected elasticsearch-php version: {$sdkVersion}"),
        };
        $this->assertSame($expectedAdapter, $client::class);
        $wrapped = EsClientFactory::wrap($raw);
        $this->assertSame($expectedAdapter, $wrapped::class);
        $this->assertSame($raw, $wrapped->raw());

        // CI 同时验证集群镜像和 SDK 所属的小版本线，避免 Composer 解析到另一条线。
        $expectedServer = getenv('ES_TEST_SERVER_VERSION');
        if ($expectedServer !== false && $expectedServer !== '') {
            $this->assertSame($expectedServer, $info['version']['number']);
            [$major, $minor] = explode('.', $expectedServer);
            $this->assertStringStartsWith("{$major}.{$minor}.", $sdkVersion);
        }
    }
}
