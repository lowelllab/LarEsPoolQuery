<?php

namespace Lowell\EsQueryBuilder\Client;

use Elastic\Transport\NodePool\Node;
use Elastic\Transport\NodePool\NodePoolInterface;
use Elastic\Transport\NodePool\Resurrect\ResurrectInterface;
use Elastic\Transport\NodePool\Selector\RoundRobin;
use Elastic\Transport\NodePool\SimpleNodePool;
use Http\Discovery\Psr17FactoryDiscovery;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\RequestTimeoutException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Wraps SimpleNodePool and periodically refreshes hosts via GET /_nodes/http.
 * Provides soft cluster discovery from seed hosts for elasticsearch-php 8.x and 9.x.
 */
class SniffingNodePool implements NodePoolInterface
{
    private SimpleNodePool $pool;
    private array $seedHosts = [];
    private int $lastSniffAt = 0;

    /** @var array<string, array{ok: bool, at: int}> 可达性探测结果缓存 */
    private array $probeCache = [];

    private ?RequestFactoryInterface $requestFactory = null;

    public function __construct(
        private readonly ResurrectInterface $resurrect,
        private readonly int $sniffIntervalSeconds,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly bool $sslVerification = true,
        private ?ClientInterface $httpClient = null,
        private readonly ?RequestMonitor $monitor = null,
    ) {
        $this->pool = new SimpleNodePool(new RoundRobin(), $this->resurrect);
    }

    public function setHosts(array $hosts): NodePoolInterface
    {
        $this->seedHosts = array_values($hosts);
        $this->pool->setHosts($this->seedHosts);
        $this->lastSniffAt = 0;
        return $this;
    }

    public function nextNode(): Node
    {
        if ($this->sniffIntervalSeconds > 0 && (time() - $this->lastSniffAt) >= $this->sniffIntervalSeconds) {
            $this->sniff();
        }
        return $this->pool->nextNode();
    }

    private function sniff(): void
    {
        $this->lastSniffAt = time();
        $candidates = $this->seedHosts;
        if ($candidates === []) {
            return;
        }

        foreach ($candidates as $seed) {
            try {
                $hosts = $this->fetchHttpHosts($seed);
            } catch (RequestTimeoutException $expired) {
                throw $expired;
            } catch (Throwable) {
                continue;
            }

            if ($hosts === []) {
                continue;
            }

            // publish_address 是集群自己看到的地址：容器内网 IP、k8s Pod IP、NAT 后地址
            // 对客户端都可能不可路由。未经探测就并进池子，RoundRobin 会把请求打进黑洞。
            $merged = array_values(array_unique(array_merge(
                $this->seedHosts,
                $this->filterReachable($hosts)
            )));
            $this->pool->setHosts($merged);
            return;
        }
    }

    /**
     * 只保留客户端确实能连上的嗅探地址；seed 视为可信不再探测。
     *
     * @param list<string> $hosts
     * @return list<string>
     */
    private function filterReachable(array $hosts): array
    {
        $seeds = array_flip($this->seedHosts);
        $now = time();
        // 探测结果缓存一段时间，避免每个嗅探周期都为同一批地址付出一次往返
        $ttl = max(60, $this->sniffIntervalSeconds * 5);
        $reachable = [];

        foreach ($hosts as $host) {
            if (isset($seeds[$host])) {
                $reachable[] = $host;
                continue;
            }

            $cached = $this->probeCache[$host] ?? null;
            if ($cached !== null && ($now - $cached['at']) < $ttl) {
                if ($cached['ok']) {
                    $reachable[] = $host;
                }
                continue;
            }

            $ok = $this->probe($host);
            $this->probeCache[$host] = ['ok' => $ok, 'at' => $now];
            if ($ok) {
                $reachable[] = $host;
            }
        }

        return $reachable;
    }

    /**
     * HEAD / 探测；只要拿到响应就算可达（401/403 也说明节点在线）。
     */
    private function probe(string $host): bool
    {
        try {
            $request = $this->getRequestFactory()->createRequest('HEAD', $this->normalizeHost($host));
            $request = $this->withBasicAuth($request);
            return $this->getHttpClient()->sendRequest($request)->getStatusCode() < 500;
        } catch (RequestTimeoutException $expired) {
            throw $expired;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function fetchHttpHosts(string $seed): array
    {
        $base = $this->normalizeHost($seed);
        $uri = rtrim($base, '/') . '/_nodes/http';
        $request = $this->getRequestFactory()->createRequest('GET', $uri);
        $request = $this->withBasicAuth($request->withHeader('Accept', 'application/json'));

        $response = $this->getHttpClient()->sendRequest($request);
        if ($response->getStatusCode() >= 300) {
            return [];
        }

        $payload = json_decode((string) $response->getBody(), true);
        if (!is_array($payload) || empty($payload['nodes']) || !is_array($payload['nodes'])) {
            return [];
        }

        $hosts = [];
        foreach ($payload['nodes'] as $node) {
            $publish = $node['http']['publish_address'] ?? null;
            if (!is_string($publish) || $publish === '') {
                continue;
            }
            // publish_address may be "hostname/1.2.3.4:9200" or "1.2.3.4:9200"
            if (str_contains($publish, '/')) {
                $publish = explode('/', $publish)[1] ?? $publish;
            }
            $scheme = str_starts_with($base, 'https') ? 'https' : 'http';
            $hosts[] = $scheme . '://' . $publish;
        }

        return $hosts;
    }

    private function normalizeHost(string $host): string
    {
        if (!str_starts_with($host, 'http://') && !str_starts_with($host, 'https://')) {
            return 'http://' . $host;
        }
        return $host;
    }

    private function withBasicAuth(RequestInterface $request): RequestInterface
    {
        if ($this->username === null || $this->password === null) {
            return $request;
        }

        return $request->withHeader(
            'Authorization',
            'Basic ' . base64_encode($this->username . ':' . $this->password)
        );
    }

    private function getHttpClient(): ClientInterface
    {
        if ($this->httpClient === null) {
            // 嗅探必须与主客户端使用同一 TLS 策略，并且必须设超时
            $this->httpClient = PsrHttpClientFactory::make($this->sslVerification, monitor: $this->monitor);
        }
        return $this->httpClient;
    }

    private function getRequestFactory(): RequestFactoryInterface
    {
        if ($this->requestFactory === null) {
            $this->requestFactory = Psr17FactoryDiscovery::findRequestFactory();
        }
        return $this->requestFactory;
    }

    /**
     * Test helper: force a sniff attempt on next nextNode().
     */
    public function resetSniffTimer(): void
    {
        $this->lastSniffAt = 0;
    }
}
