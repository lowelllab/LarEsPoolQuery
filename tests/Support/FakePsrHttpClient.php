<?php

namespace Lowell\EsQueryBuilder\Tests\Support;

use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * 可编程 PSR-18 客户端：按 "METHOD uri" 命中预设响应，未登记的地址一律视为连不上，
 * 用来模拟 publish_address 指向容器内网这类客户端无法路由的场景。
 */
class FakePsrHttpClient implements ClientInterface
{
    /** @var list<string> 已发生的请求，形如 "HEAD http://127.0.0.1:9200" */
    public array $calls = [];

    /** @var array<string, array{status: int, body?: string}> */
    private array $routes;

    /**
     * @param array<string, array{status: int, body?: string}> $routes
     */
    public function __construct(array $routes = [])
    {
        $this->routes = $routes;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $key = self::key($request->getMethod(), (string) $request->getUri());
        $this->calls[] = $key;

        if (!isset($this->routes[$key])) {
            throw new RuntimeException('Connection timed out for ' . $key);
        }

        $route = $this->routes[$key];

        return Psr17FactoryDiscovery::findResponseFactory()
            ->createResponse($route['status'])
            ->withBody(Psr17FactoryDiscovery::findStreamFactory()->createStream($route['body'] ?? ''));
    }

    public function countCalls(string $method, string $uri): int
    {
        $key = self::key($method, $uri);

        return count(array_filter($this->calls, static fn (string $call): bool => $call === $key));
    }

    private static function key(string $method, string $uri): string
    {
        return $method . ' ' . rtrim($uri, '/');
    }
}
