<?php

namespace Lowell\EsQueryBuilder\Client;

use Closure;
use Elastic\Transport\NodePool\Node;
use Elastic\Transport\NodePool\NodePoolInterface;
use Elastic\Transport\NodePool\Resurrect\ResurrectInterface;
use Elastic\Transport\NodePool\Selector\RoundRobin;
use Elastic\Transport\NodePool\SimpleNodePool;
use Http\Discovery\Psr17FactoryDiscovery;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\RequestTimeoutException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Wraps SimpleNodePool and periodically refreshes hosts via GET /_nodes/http.
 * Provides soft cluster discovery from seed hosts for elasticsearch-php 8.x and 9.x.
 */
class SniffingNodePool implements NodePoolInterface
{
    private SimpleNodePool $pool;
    private array $seedHosts = [];
    private ?float $lastSniffAt = null;
    private int $generation = 0;
    private readonly int $maxHosts;
    private readonly float $sniffTimeout;

    /** @var array<string, array{ok: bool, at: float}> 仅保留最近一次拓扑中仍存在的发布地址。 */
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
        array $options = [],
        private readonly ?Closure $clock = null,
    ) {
        $limit = $options['sniff_max_hosts'] ?? 256;
        if ((!is_int($limit) && !is_string($limit))
            || filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('node_pool.sniff_max_hosts must be a positive integer.');
        }
        $timeout = $options['sniff_timeout'] ?? 5;
        if (!is_numeric($timeout) || !is_finite((float) $timeout) || $timeout < 0.001 || $timeout > 2147483) {
            throw new InvalidArgumentException('node_pool.sniff_timeout must be between 0.001 and 2147483 seconds.');
        }
        $this->maxHosts = (int) $limit;
        $this->sniffTimeout = (float) $timeout;
        $this->pool = new SimpleNodePool(new RoundRobin(), $this->resurrect);
    }

    public function setHosts(array $hosts): NodePoolInterface
    {
        $this->seedHosts = array_values($hosts);
        $this->pool->setHosts($this->seedHosts);
        ++$this->generation;
        $this->probeCache = [];
        $this->lastSniffAt = null;
        return $this;
    }

    public function nextNode(): Node
    {
        if ($this->sniffIntervalSeconds > 0
            && ($this->lastSniffAt === null || $this->now() - $this->lastSniffAt >= $this->sniffIntervalSeconds)) {
            $this->sniff();
        }
        return $this->pool->nextNode();
    }

    private function now(): float
    {
        return $this->clock === null ? hrtime(true) / 1e9 : ($this->clock)();
    }

    private function sniff(): void
    {
        $this->lastSniffAt = $this->now();
        $deadline = $this->lastSniffAt + $this->sniffTimeout;
        $generation = ++$this->generation;
        $hosts = [];
        foreach ($this->seedHosts as $seed) {
            if ($generation !== $this->generation || $deadline - $this->now() < 0.001) {
                break;
            }
            try {
                $hosts = $this->fetchHttpHosts($seed, $deadline);
            } catch (RequestTimeoutException $expired) {
                throw $expired;
            } catch (Throwable) {
                continue;
            }

            if ($hosts !== []) {
                break;
            }
        }
        // 更换种子或另一 Fiber 已开始更新时，迟到的探测结果不能覆盖新拓扑。
        $cache = $this->filterReachable($hosts, $deadline, $generation);
        if ($generation !== $this->generation) {
            return;
        }
        $this->probeCache = $cache;
        $reachable = array_keys(array_filter($cache, static fn ($entry) => $entry['ok']));
        $this->pool->setHosts(array_merge($this->seedHosts, $reachable));
    }

    /**
     * 只保留客户端确实能连上的嗅探地址；seed 视为可信不再探测。
     *
     * @param list<string> $hosts
     * @return array<string, array{ok:bool, at:float}>
     */
    private function filterReachable(array $hosts, float $deadline, int $generation): array
    {
        $seeds = array_flip(array_map($this->normalizeHost(...), $this->seedHosts));
        $ttl = max(60, $this->sniffIntervalSeconds * 5);
        $reachable = $failed = [];
        $remaining = $this->maxHosts;

        foreach ($hosts as $host) {
            if ($generation !== $this->generation || count($reachable) >= $this->maxHosts) {
                break;
            }
            if (isset($seeds[$host])) {
                continue;
            }

            $cached = $this->probeCache[$host] ?? null;
            $now = $this->now();
            if ($cached === null || $now - $cached['at'] >= $ttl) {
                if (!$remaining || $deadline - $now < 0.001) {
                    continue;
                }
                --$remaining;
                $ok = $this->probe($host, $deadline);
                if ($ok === null) {
                    continue;
                }
                $cached = ['ok' => $ok, 'at' => $now];
            }

            if ($cached['ok']) {
                $reachable[$host] = $cached;
            } else {
                $failed[$host] = $cached;
            }
        }

        // 正负结果共用容量。不可达地址不占用可用节点的名额。
        return $reachable + array_slice($failed, 0, $this->maxHosts - count($reachable), true);
    }

    /**
     * HEAD / 探测；只要拿到响应就算可达（401/403 也说明节点在线）。
     */
    private function probe(string $host, float $deadline): ?bool
    {
        try {
            $request = $this->getRequestFactory()->createRequest('HEAD', $this->normalizeHost($host));
            $request = $this->withBasicAuth($request);
            $response = $this->send($request, $deadline);
            return $response === null ? null : $response->getStatusCode() < 500;
        } catch (RequestTimeoutException $expired) {
            throw $expired;
        } catch (Throwable) {
            return $this->now() >= $deadline ? null : false;
        }
    }

    private function send(RequestInterface $request, float $deadline): ?ResponseInterface
    {
        $client = $this->getHttpClient();
        $remaining = $deadline - $this->now();
        if ($remaining < 0.001) {
            return null;
        }
        // 外部 PSR-18 客户端自行设置网络超时，仍会在每次发包前检查本轮预算。
        return $client instanceof MonitoredHttpClient
            ? $client->sendProbe($request, $remaining)
            : $client->sendRequest($request);
    }

    /**
     * @return list<string>
     */
    private function fetchHttpHosts(string $seed, float $deadline): array
    {
        $base = $this->normalizeHost($seed);
        $uri = rtrim($base, '/') . '/_nodes/http';
        $request = $this->getRequestFactory()->createRequest('GET', $uri);
        $request = $this->withBasicAuth($request->withHeader('Accept', 'application/json'));

        $response = $this->send($request, $deadline);
        if ($response === null || $response->getStatusCode() >= 300) {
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
            $hosts[$scheme . '://' . $publish] = true;
        }

        return array_keys($hosts);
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
            $this->httpClient = PsrHttpClientFactory::make($this->sslVerification, monitor: $this->monitor ?? new RequestMonitor());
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
        $this->lastSniffAt = null;
    }
}
