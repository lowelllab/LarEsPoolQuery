<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Support;

use Elastic\Elasticsearch\ClientBuilder as ModernBuilder;
use Elasticsearch\ClientBuilder as LegacyBuilder;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Ring\Core;
use GuzzleHttp\Ring\Exception\ConnectException as RingConnectException;
use GuzzleHttp\Ring\Future\CompletedFutureArray;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** 使用官方 SDK 的真实重试路径。集成测试仅在 ES 成功响应后模拟一次响应丢失。 */
final class LostResponse implements ClientInterface
{
    public int $attempts = 0;
    public bool $dropped = false;

    public function __construct(private readonly bool $live = false, private readonly ?string $method = null)
    {
    }

    public function client(): EsClientInterface
    {
        $host = $this->live ? (getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200') : 'http://es.invalid:9200';
        // 两个连接指向同一测试节点，确保即便第一个被标死也有可重试的连接。
        $hosts = [$host, $host];
        $retries = EsClientFactory::resolveRetries(null, $hosts);
        if (class_exists(LegacyBuilder::class)) {
            $builder = LegacyBuilder::create()->setHandler($this->legacyHandler());
        } else {
            $builder = ModernBuilder::create()->setHttpClient($this);
        }
        $builder->setHosts($hosts)->setRetries($retries);
        if ($this->live) {
            $builder->setBasicAuthentication(getenv('ES_USERNAME') ?: 'elastic', getenv('ES_PASSWORD'));
        }
        return EsClientFactory::wrap($builder->build());
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if ($this->live && $this->method !== null && $this->method !== $request->getMethod()) {
            return (new Client(['timeout' => 15]))->sendRequest($request);
        }
        ++$this->attempts;
        if ($this->live) {
            $response = (new Client(['timeout' => 15]))->sendRequest($request);
            if ($this->dropped || $response->getStatusCode() >= 300) {
                return $response;
            }
        }
        $this->dropped = true;
        throw new ConnectException('Simulated lost response', $request);
    }

    private function legacyHandler(): callable
    {
        $send = LegacyBuilder::singleHandler();
        return function (array $request) use ($send) {
            if ($this->live && $this->method !== null && $this->method !== $request['http_method']) {
                return $send($request);
            }
            ++$this->attempts;
            $result = $this->live ? $send($request) : new CompletedFutureArray([
                'status' => 200, 'body' => '', 'effective_url' => 'http://es.invalid:9200',
                'transfer_stats' => ['total_time' => 0],
            ]);
            return Core::proxy($result, function (array $response) {
                if ($this->live && ($this->dropped || ($response['status'] ?? 500) >= 300)) {
                    return $response;
                }
                $this->dropped = true;
                $response['error'] = new RingConnectException('Simulated lost response');
                $response['curl']['errno'] = 28;
                return $response;
            });
        };
    }
}
