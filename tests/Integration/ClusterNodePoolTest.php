<?php

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Client\SniffingNodePool;
use Lowell\EsQueryBuilder\Tests\TestCase;
use ReflectionObject;

class ClusterNodePoolTest extends TestCase
{
    public function test_resurrect_and_sniff_pool_can_talk_to_cluster(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing');
        }
        if (!class_exists(\Elastic\Elasticsearch\ClientBuilder::class)) {
            // 软嗅探节点池是 8.x 传输层特性，7.x 走 sniff_on_start
            $this->markTestSkipped('elasticsearch-php 8.x not installed');
        }

        $client = EsClientFactory::fromConfig([
            'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
            'username' => getenv('ES_USERNAME') ?: 'elastic',
            'password' => getenv('ES_PASSWORD'),
            'ssl_verification' => false,
            'retries' => null,
            'node_pool' => [
                'resurrect' => true,
                'sniff_interval' => 1,
            ],
        ]);

        $info = $client->info();
        $this->assertNotEmpty($info['version']['number'] ?? null);

        // Force sniff path then request again
        $raw = $client->raw();
        $ref = new ReflectionObject($raw);
        $transportProp = $ref->getProperty('transport');
        $transportProp->setAccessible(true);
        $pool = $transportProp->getValue($raw)->getNodePool();
        $this->assertInstanceOf(SniffingNodePool::class, $pool);
        $pool->resetSniffTimer();

        $info2 = $client->info();
        $this->assertNotEmpty($info2['cluster_name'] ?? null);
    }
}
