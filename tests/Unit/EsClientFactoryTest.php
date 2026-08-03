<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\SniffingNodePool;
use Lowell\EsQueryBuilder\Tests\TestCase;
use ReflectionObject;

class EsClientFactoryTest extends TestCase
{
    public function test_resolve_retries_defaults_to_host_count(): void
    {
        $this->assertSame(3, EsClientFactory::resolveRetries(null, ['a', 'b', 'c']));
        $this->assertSame(2, EsClientFactory::resolveRetries(2, ['a', 'b', 'c']));
        $this->assertSame(1, EsClientFactory::resolveRetries(null, []));
    }

    public function test_from_config_builds_v8_client_with_resurrect_and_sniff_pool(): void
    {
        if (!class_exists(\Elastic\Elasticsearch\ClientBuilder::class)) {
            $this->markTestSkipped('elasticsearch-php 8.x not installed');
        }

        $client = EsClientFactory::fromConfig([
            'hosts' => ['http://127.0.0.1:9200', 'http://127.0.0.1:9201'],
            'username' => 'elastic',
            'password' => 'secret',
            'ssl_verification' => false,
            'retries' => null,
            'node_pool' => [
                'resurrect' => true,
                'sniff_interval' => 30,
            ],
        ]);

        $this->assertInstanceOf(Elasticsearch8Adapter::class, $client);

        $raw = $client->raw();
        $ref = new ReflectionObject($raw);
        // Transport holds node pool; ensure sniffing pool was injected when interval > 0
        $transportProp = null;
        foreach ($ref->getProperties() as $prop) {
            if ($prop->getName() === 'transport') {
                $transportProp = $prop;
                break;
            }
        }
        $this->assertNotNull($transportProp);
        $transportProp->setAccessible(true);
        $transport = $transportProp->getValue($raw);
        $pool = $transport->getNodePool();
        $this->assertInstanceOf(SniffingNodePool::class, $pool);
    }
}
