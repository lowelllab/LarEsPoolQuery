<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Elastic\Transport\NodePool\Node;
use Elastic\Transport\NodePool\Resurrect\NoResurrect;
use Fiber;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\BasicAuthElasticsearchResurrect;
use Lowell\EsQueryBuilder\Client\MonitoredHttpClient;
use Lowell\EsQueryBuilder\Client\SniffingNodePool;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\RequestTimeoutException;
use Lowell\EsQueryBuilder\Tests\Support\FakePsrHttpClient;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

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
            $this->markTestSkipped('Node pool tests require elasticsearch-php 8.x or 9.x.');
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

    public function test_ten_thousand_topology_changes_remove_departed_hosts_and_cache_failures(): void
    {
        // 按需生成响应，测试客户端也不保留历史地址。
        $http = new class implements ClientInterface {
            public int $round = 0;
            public int $probes = 0;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                if ($request->getMethod() === 'HEAD') {
                    return new Response(++$this->probes % 2 ? 503 : 200);
                }
                if (++$this->round > 10000) {
                    return new Response(503);
                }
                $address = "node-{$this->round}.invalid:9200";
                return new Response(200, [], json_encode(['nodes' => [
                    ['http' => ['publish_address' => $address]],
                ]]));
            }
        };
        $pool = new SniffingNodePool(new NoResurrect(), 60, httpClient: $http);
        $pool->setHosts([self::SEED]);
        $cache = new ReflectionProperty($pool, 'probeCache');
        $peak = 0;
        for ($i = 0; $i < 10000; ++$i) {
            $pool->resetSniffTimer();
            $pool->nextNode();
            $peak = max($peak, count($cache->getValue($pool)));
        }
        $this->assertSame(1, $peak);
        $this->assertSame(10000, $http->probes);
        $this->assertSame(['http://node-10000.invalid:9200'], array_keys($cache->getValue($pool)));
        $this->assertSame([self::SEED, 'http://node-10000.invalid:9200'], $this->rotation($pool));
        $pool->resetSniffTimer();
        $this->assertSame([self::SEED], $this->rotation($pool));
        $this->assertSame([], $cache->getValue($pool));
    }

    public function test_capacity_limits_unique_probes_and_retains_reachable_hosts_before_failed_ones(): void
    {
        $now = 0.0;
        $nodes = array_map(static fn ($host) => ['http' => ['publish_address' => $host . ':9200']], [
            '127.0.0.1', '127.0.0.2', 'name/127.0.0.2', '127.0.0.3', '127.0.0.4',
        ]);
        $http = new FakePsrHttpClient([
            'GET ' . self::SEED . '/_nodes/http' => ['status' => 200, 'body' => json_encode(compact('nodes'))],
            'HEAD http://127.0.0.2:9200' => ['status' => 503],
            'HEAD http://127.0.0.3:9200' => ['status' => 200],
            'HEAD http://127.0.0.4:9200' => ['status' => 200],
        ]);
        $pool = new SniffingNodePool(
            new NoResurrect(), 1, httpClient: $http, options: ['sniff_max_hosts' => 2],
            clock: static function () use (&$now) { return $now; },
        );
        $pool->setHosts([self::SEED]);
        $cache = new ReflectionProperty($pool, 'probeCache');
        $this->assertSame([self::SEED, 'http://127.0.0.3:9200'], $this->rotation($pool));
        $this->assertCount(3, $http->calls);
        $this->assertCount(2, $cache->getValue($pool));
        $now = 1;
        $this->assertSame([self::SEED, 'http://127.0.0.3:9200', 'http://127.0.0.4:9200'], $this->rotation($pool));
        $this->assertCount(5, $http->calls);
        $this->assertSame(['http://127.0.0.3:9200', 'http://127.0.0.4:9200'], array_keys($cache->getValue($pool)));
        $now = 61;
        $pool->nextNode();
        $this->assertSame(2, $http->countCalls('HEAD', 'http://127.0.0.3:9200'));
        $pool->setHosts(['http://new.invalid:9200']);
        $this->assertSame([], $cache->getValue($pool));
    }

    public function test_delayed_probe_cannot_restore_old_hosts_after_seeds_change(): void
    {
        $pool = new SniffingNodePool(new NoResurrect(), 60);
        $pool->setHosts([self::SEED]);
        $http = $this->mockSniff($pool, [
            new Response(200, [], $this->nodesPayload()),
            static function () {
                Fiber::suspend();
                return new Response(200);
            },
        ]);
        $first = new Fiber(fn () => $pool->nextNode());
        $first->start();
        $pool->setHosts(['http://new.invalid:9200']);
        $first->resume();
        $this->assertSame('new.invalid', $first->getReturn()->getUri()->getHost());
        $this->assertSame([], (new ReflectionProperty($pool, 'probeCache'))->getValue($pool));
        $this->assertCount(0, $http);
    }

    #[TestWith(['sniff_max_hosts', 0])]
    #[TestWith(['sniff_max_hosts', '2.5'])]
    #[TestWith(['sniff_max_hosts', true])]
    #[TestWith(['sniff_timeout', 0.0009])]
    #[TestWith(['sniff_timeout', INF])]
    #[TestWith(['sniff_timeout', '10s'])]
    public function test_invalid_sniff_limits_are_rejected(string $key, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key);
        new SniffingNodePool(new NoResurrect(), 60, options: [$key => $value]);
    }

    private function mockSniff(SniffingNodePool $pool, array $responses): MockHandler
    {
        $http = (new ReflectionMethod($pool, 'getHttpClient'))->invoke($pool);
        $this->assertInstanceOf(MonitoredHttpClient::class, $http);
        $client = (new ReflectionProperty($http, 'client'))->getValue($http);
        $this->assertInstanceOf(Client::class, $client);
        $handler = new MockHandler($responses);
        $client->getConfig('handler')->setHandler($handler);
        return $handler;
    }

    public function test_each_get_and_head_obeys_the_remaining_sniff_budget_without_consuming_request_attempts(): void
    {
        $now = 10.0;
        $clock = static function () use (&$now) { return $now; };
        $events = $timeouts = [];
        $monitor = new RequestMonitor([
            'probe_timeout' => 0.75, 'total_timeout' => 1.5,
            'observability' => ['observer' => static function ($event) use (&$events) { $events[] = $event; }],
        ], $clock);
        $pool = new SniffingNodePool(
            new NoResurrect(), 60, monitor: $monitor, options: ['sniff_timeout' => 1], clock: $clock,
        );
        $pool->setHosts([self::SEED]);
        $http = $this->mockSniff($pool, [
            function ($request, $options) use (&$now, &$timeouts) {
                $timeouts[] = [$options['timeout'], $options['connect_timeout']];
                $now += 0.625;
                return new Response(200, [], $this->nodesPayload());
            },
            static function ($request, $options) use (&$now, &$timeouts) {
                $timeouts[] = [$options['timeout'], $options['connect_timeout']];
                $now += 0.375;
                return new Response(200);
            },
            new Response(200),
        ]);
        $uris = $monitor->run('info', fn () => $this->rotation($pool));
        $this->assertSame([self::SEED, 'http://127.0.0.2:9200'], $uris);
        $this->assertSame([[0.75, 0.75], [0.375, 0.375]], $timeouts);
        $this->assertCount(1, $http);
        $this->assertSame(2, $events[0]['probes']);
        $this->assertSame(0, $events[0]['attempts']);
        $this->assertCount(1, (new ReflectionProperty($pool, 'probeCache'))->getValue($pool));
    }

    public function test_request_deadline_exceeded_while_discovering_is_still_reported(): void
    {
        $now = 0.0;
        $clock = static function () use (&$now) { return $now; };
        $monitor = new RequestMonitor(['total_timeout' => 0.5], $clock);
        $pool = new SniffingNodePool(new NoResurrect(), 60, monitor: $monitor, clock: $clock);
        $pool->setHosts([self::SEED]);
        $http = $this->mockSniff($pool, [
            function () use (&$now) {
                $now += 0.5;
                return new Response(200, [], $this->nodesPayload());
            },
            new Response(200),
        ]);
        $this->expectException(RequestTimeoutException::class);
        try {
            $monitor->run('info', fn () => $this->rotation($pool));
        } finally {
            $this->assertCount(1, $http);
            $this->assertSame(0.5, $http->getLastOptions()['timeout']);
        }
    }

    public function test_resurrection_sends_authenticated_head_and_obeys_tls_and_timeout(): void
    {
        $resurrect = new BasicAuthElasticsearchResurrect('test-user', 'test-password', false);
        $node = new Node('https://seed.example:9200');
        // 只替换 Guzzle 的底层传输，让测试覆盖生产代码实际构造的客户端及请求选项。
        $client = (new ReflectionMethod($resurrect, 'getClient'))->invoke($resurrect);
        $this->assertInstanceOf(Client::class, $client);
        $handler = new MockHandler([new Response(200), new Response(401), new RuntimeException('timeout')]);
        $client->getConfig('handler')->setHandler($handler);

        $this->assertTrue($resurrect->ping($node));
        $this->assertSame('HEAD', $handler->getLastRequest()->getMethod());
        $this->assertSame('Basic ' . base64_encode('test-user:test-password'), $handler->getLastRequest()->getHeaderLine('Authorization'));
        $this->assertFalse($handler->getLastOptions()['verify']);
        $this->assertSame(2.0, $handler->getLastOptions()['connect_timeout']);
        $this->assertSame(2.0, $handler->getLastOptions()['timeout']);
        $this->assertFalse($resurrect->ping($node), '401 不应使故障节点复活');
        $this->assertFalse($resurrect->ping($node), '探活失败时继续选择其它节点');
    }

    public function test_sniffing_uses_bounded_http_client_with_tls_verification_by_default(): void
    {
        $pool = new SniffingNodePool(new NoResurrect(), 60);
        $pool->setHosts(['https://seed.example:9200']);
        $handler = $this->mockSniff($pool, [new Response(200, [], '{"nodes":{}}')]);

        $pool->nextNode();
        $this->assertSame('GET', $handler->getLastRequest()->getMethod());
        $this->assertSame('/_nodes/http', $handler->getLastRequest()->getUri()->getPath());
        $this->assertFalse($handler->getLastRequest()->hasHeader('Authorization'));
        $this->assertTrue($handler->getLastOptions()['verify']);
        $this->assertSame(2.0, $handler->getLastOptions()['connect_timeout']);
        $this->assertSame(2.0, $handler->getLastOptions()['timeout']);
    }
}
