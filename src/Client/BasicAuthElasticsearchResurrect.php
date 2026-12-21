<?php

namespace Lowell\EsQueryBuilder\Client;

use Elastic\Transport\NodePool\Node;
use Elastic\Transport\NodePool\Resurrect\ResurrectInterface;
use Http\Discovery\Psr17FactoryDiscovery;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\RequestTimeoutException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Throwable;

/**
 * Ping dead nodes with HEAD / and optional Basic Auth (official ElasticsearchResurrect has no auth).
 */
class BasicAuthElasticsearchResurrect implements ResurrectInterface
{
    private ?ClientInterface $client = null;
    private ?RequestFactoryInterface $requestFactory = null;

    public function __construct(
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly bool $sslVerification = true,
        private readonly ?RequestMonitor $monitor = null,
    ) {
    }

    public function ping(Node $node): bool
    {
        try {
            $request = $this->getRequestFactory()->createRequest('HEAD', $node->getUri());
            if ($this->username !== null && $this->password !== null) {
                $request = $request->withHeader(
                    'Authorization',
                    'Basic ' . base64_encode($this->username . ':' . $this->password)
                );
            }

            $response = $this->getClient()->sendRequest($request);
            return $response->getStatusCode() === 200;
        } catch (RequestTimeoutException $expired) {
            throw $expired;
        } catch (Throwable) {
            return false;
        }
    }

    private function getClient(): ClientInterface
    {
        if ($this->client === null) {
            // 探活必须与主客户端使用同一 TLS 策略，否则自签证书集群下 dead 节点永远无法复活
            $this->client = PsrHttpClientFactory::make($this->sslVerification, monitor: $this->monitor);
        }
        return $this->client;
    }

    private function getRequestFactory(): RequestFactoryInterface
    {
        if ($this->requestFactory === null) {
            $this->requestFactory = Psr17FactoryDiscovery::findRequestFactory();
        }
        return $this->requestFactory;
    }
}
