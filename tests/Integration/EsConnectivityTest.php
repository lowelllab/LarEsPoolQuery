<?php

namespace Lowell\EsQueryBuilder\Tests\Integration;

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
    }
}
