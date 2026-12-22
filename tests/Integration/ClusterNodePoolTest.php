<?php

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Elasticsearch\Client as LegacyClient;
use Elasticsearch\Connections\ConnectionInterface;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Client\SniffingNodePool;
use Lowell\EsQueryBuilder\Tests\TestCase;

class ClusterNodePoolTest extends TestCase
{
    public function test_client_node_pool_can_talk_to_cluster(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing');
        }

        $probes = [];
        $config = [
            'hosts' => [getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200'],
            'username' => getenv('ES_USERNAME') ?: 'elastic',
            'password' => getenv('ES_PASSWORD'),
            'ssl_verification' => false,
            'retries' => null,
            'observability' => ['observer' => static function (array $event) use (&$probes) {
                if ($event['operation'] === 'info') {
                    $probes[] = $event['probes'];
                }
            }],
            'node_pool' => [
                'resurrect' => true,
                'sniff_interval' => 1,
                'sniff_max_hosts' => 1,
                'sniff_timeout' => 3,
            ],
        ];
        $client = EsClientFactory::fromConfig($config);

        $info = $client->info();
        $this->assertNotEmpty($info['version']['number'] ?? null);

        $raw = $client->raw();
        if ($raw instanceof LegacyClient) {
            // 7.x 使用原生连接池，sniff_interval 仅适用于 8.x/9.x。
            $this->assertInstanceOf(ConnectionInterface::class, $raw->transport->getLastConnection());
        } else {
            $pool = $raw->getTransport()->getNodePool();
            $this->assertInstanceOf(SniffingNodePool::class, $pool);
            $this->assertGreaterThanOrEqual(1, $probes[0]);
            $this->assertLessThanOrEqual(2, $probes[0]);
            $pool->resetSniffTimer();

            // 单独用固定的种子节点验证真实 HEAD / 探活，避免定时嗅探换池掩盖探活失败。
            $config['node_pool']['sniff_interval'] = 0;
            $fixed = EsClientFactory::fromConfig($config);
            $node = $fixed->raw()->getTransport()->getNodePool()->nextNode();
            $node->markAlive(false);
            $this->assertSame($info['cluster_name'], $fixed->info()['cluster_name']);
            $this->assertTrue($node->isAlive());
        }

        $info2 = $client->info();
        $this->assertNotEmpty($info['cluster_name'] ?? null);
        $this->assertSame($info['cluster_name'], $info2['cluster_name'] ?? null);
    }
}
