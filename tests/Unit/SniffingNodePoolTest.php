<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Elastic\Transport\NodePool\Resurrect\NoResurrect;
use Lowell\EsQueryBuilder\Client\SniffingNodePool;
use Lowell\EsQueryBuilder\Tests\Support\FakePsrHttpClient;
use Lowell\EsQueryBuilder\Tests\TestCase;

/**
 * 软嗅探必须先验证 publish_address 是否可达再并入节点池，
 * 否则容器内网 / k8s Pod IP 会被轮询到，请求打进黑洞直到超时。
 */
class SniffingNodePoolTest extends TestCase
{
    private const SEED = 'http://127.0.0.1:9200';

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(\Elastic\Transport\NodePool\SimpleNodePool::class)) {
            $this->markTestSkipped('elastic/transport (elasticsearch-php 8.x) not installed');
        }
    }

    private function nodesPayload(): string
    {
        return json_encode([
            'nodes' => [
                'n1' => ['http' => ['publish_address' => '127.0.0.1:9200']],
                'n2' => ['http' => ['publish_address' => '127.0.0.2:9200']],
                'n3' => ['http' => ['publish_address' => '172.20.0.2:9200']],
            ],
        ]);
    }

    private function pool(FakePsrHttpClient $http, int $interval = 60): SniffingNodePool
    {
        $pool = new SniffingNodePool(new NoResurrect(), $interval, null, null, false, $http);
        $pool->setHosts([self::SEED]);

        return $pool;
    }

    /**
     * @return list<string>
     */
    private function rotation(SniffingNodePool $pool, int $times = 8): array
    {
        $uris = [];
        for ($i = 0; $i < $times; $i++) {
            $uris[] = rtrim((string) $pool->nextNode()->getUri(), '/');
        }
        $uris = array_values(array_unique($uris));
        sort($uris);

        return $uris;
    }

    public function test_unreachable_published_address_is_not_added_to_pool(): void
    {
        $http = new FakePsrHttpClient([
            'GET http://127.0.0.1:9200/_nodes/http' => ['status' => 200, 'body' => $this->nodesPayload()],
            // 172.20.0.2 未登记 => 探测抛异常，等同于连不上
            'HEAD http://127.0.0.2:9200' => ['status' => 200],
        ]);

        $uris = $this->rotation($this->pool($http));

        $this->assertSame(['http://127.0.0.1:9200', 'http://127.0.0.2:9200'], $uris);
        $this->assertNotContains('http://172.20.0.2:9200', $uris);
    }

    public function test_unreachable_address_is_probed_before_being_rejected(): void
    {
        $http = new FakePsrHttpClient([
            'GET http://127.0.0.1:9200/_nodes/http' => ['status' => 200, 'body' => $this->nodesPayload()],
            'HEAD http://127.0.0.2:9200' => ['status' => 200],
        ]);

        $this->rotation($this->pool($http));

        $this->assertSame(1, $http->countCalls('HEAD', 'http://172.20.0.2:9200'));
        $this->assertSame(1, $http->countCalls('HEAD', 'http://127.0.0.2:9200'));
        // seed 是宿主自己配的，视为可信，不必再探
        $this->assertSame(0, $http->countCalls('HEAD', self::SEED));
    }

    public function test_probe_result_is_cached_across_sniff_cycles(): void
    {
        $http = new FakePsrHttpClient([
            'GET http://127.0.0.1:9200/_nodes/http' => ['status' => 200, 'body' => $this->nodesPayload()],
            'HEAD http://127.0.0.2:9200' => ['status' => 200],
        ]);
        $pool = $this->pool($http);

        $pool->nextNode();
        $pool->resetSniffTimer();
        $pool->nextNode();

        $this->assertSame(2, $http->countCalls('GET', 'http://127.0.0.1:9200/_nodes/http'), '应确实嗅探了两轮');
        $this->assertSame(1, $http->countCalls('HEAD', 'http://172.20.0.2:9200'), '探测结果应被缓存');
    }

    public function test_pool_falls_back_to_seeds_when_sniff_fails(): void
    {
        // 连 /_nodes/http 都拿不到 => 池子必须原样保留 seed，不能被清空
        $uris = $this->rotation($this->pool(new FakePsrHttpClient()));

        $this->assertSame([self::SEED], $uris);
    }

    public function test_reachable_published_address_joins_rotation(): void
    {
        $http = new FakePsrHttpClient([
            'GET http://127.0.0.1:9200/_nodes/http' => ['status' => 200, 'body' => $this->nodesPayload()],
            'HEAD http://127.0.0.2:9200' => ['status' => 200],
            // 401 也说明节点在线，只是这次探测没带够凭据
            'HEAD http://172.20.0.2:9200' => ['status' => 401],
        ]);

        $uris = $this->rotation($this->pool($http));

        $this->assertContains('http://172.20.0.2:9200', $uris);
    }
}
