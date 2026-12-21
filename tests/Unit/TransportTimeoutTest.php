<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Ring\Exception\ConnectException as RingConnectException;
use GuzzleHttp\Ring\Future\CompletedFutureArray;
use Lowell\EsQueryBuilder\Client\MonitoredHttpClient;
use Lowell\EsQueryBuilder\Client\MonitoredRingHandler;
use Lowell\EsQueryBuilder\Client\PsrHttpClientFactory;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Observability\RequestTimeoutException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class TransportTimeoutTest extends TestCase
{
    private float $now = 10.0;
    private array $events = [];

    private function monitor(): RequestMonitor
    {
        return new RequestMonitor([
            'connect_timeout' => '0.5', 'request_timeout' => 1, 'total_timeout' => 2, 'probe_timeout' => 0.25,
            'observability' => ['observer' => function (array $event) {
                $this->events[] = $event;
            }],
        ], fn () => $this->now);
    }

    /** 保留生产构造路径和 Guzzle 默认中间件，只替换实际网络调用。 */
    private function mockHttp(MonitoredHttpClient $transport, array $queue): MockHandler
    {
        $client = (new ReflectionProperty($transport, 'client'))->getValue($transport);
        $this->assertInstanceOf(Client::class, $client);
        $mock = new MockHandler($queue);
        $client->getConfig('handler')->setHandler($mock);
        return $mock;
    }

    public function test_psr_transport_recomputes_remaining_time_and_preserves_network_exceptions(): void
    {
        $monitor = $this->monitor();
        $request = new Request('POST', 'https://test.invalid/_search');
        $timeout = new ConnectException('simulated', $request, null, ['errno' => 28]);
        $http = PsrHttpClientFactory::forRequests(false, $monitor);
        $mock = $this->mockHttp($http, [$timeout, new Response(200)]);
        $monitor->run('search', function () use ($http, $mock, $request, $timeout) {
            try {
                $http->sendRequest($request);
                $this->fail('Expected timeout.');
            } catch (ConnectException $failure) {
                $this->assertSame($timeout, $failure);
            }
            $options = $mock->getLastOptions();
            $this->assertFalse($options['verify']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertFalse($options['http_errors']);
            $this->assertSame(0.5, $options['connect_timeout']);
            $this->assertSame(1.0, $options['timeout']);
            $this->now += 1.875;
            $this->assertSame(200, $http->sendRequest($request)->getStatusCode());
            $this->assertSame(0.125, $mock->getLastOptions()['connect_timeout']);
            $this->assertSame(0.125, $mock->getLastOptions()['timeout']);
            return [];
        });
        $this->assertCount(1, $this->events);
        $this->assertSame(2, $this->events[0]['attempts']);
        $this->assertSame('timeout', $this->events[0]['retry_reason']);
        $this->assertSame(200, $this->events[0]['status']);
    }

    public function test_psr_probes_are_separately_bounded_and_do_not_consume_attempts(): void
    {
        $monitor = $this->monitor();
        $probe = PsrHttpClientFactory::make(true, monitor: $monitor);
        $request = new Request('HEAD', 'https://test.invalid/');
        $timeout = new ConnectException('simulated', $request, null, ['errno' => 28]);
        $mock = $this->mockHttp($probe, [$timeout, new Response(401), new Response(302), new Response(200)]);
        $this->expectException(RequestTimeoutException::class);
        try {
            $monitor->run('info', function () use ($probe, $mock, $request, $timeout) {
                try {
                    $probe->sendRequest($request);
                    $this->fail('Expected probe timeout.');
                } catch (ConnectException $failure) {
                    $this->assertSame($timeout, $failure);
                }
                $this->assertSame(401, $probe->sendRequest($request)->getStatusCode());
                $this->assertTrue($mock->getLastOptions()['verify']);
                $this->assertSame(0.25, $mock->getLastOptions()['connect_timeout']);
                $this->assertSame(0.25, $mock->getLastOptions()['timeout']);
                $this->now += 1.875;
                $this->assertSame(302, $probe->sendRequest($request)->getStatusCode());
                $this->assertSame(0.125, $mock->getLastOptions()['timeout']);
                $this->now += 0.125;
                $probe->sendRequest($request);
                return [];
            });
        } finally {
            $this->assertCount(1, $mock);
            $this->assertSame(0, $this->events[0]['attempts']);
            $this->assertSame(3, $this->events[0]['probes']);
            $this->assertSame(3, $this->events[0]['failed_probes']);
            $this->assertTrue($this->events[0]['budget_exhausted']);
        }
    }

    public function test_expired_budget_stops_the_installed_sdk_transport_before_io(): void
    {
        $monitor = $this->monitor();
        if (class_exists(CompletedFutureArray::class)) {
            $transport = new MonitoredRingHandler(fn () => $this->fail('ES 7 must not send.'), $monitor);
            $send = fn () => $transport(['http_method' => 'POST', 'uri' => '/_search']);
        } else {
            $transport = PsrHttpClientFactory::forRequests(true, $monitor);
            $this->mockHttp($transport, [fn () => $this->fail('ES 8/9 must not send.')]);
            $send = fn () => $transport->sendRequest(new Request('POST', 'https://test.invalid/_search'));
        }
        $this->expectException(RequestTimeoutException::class);
        $monitor->run('search', function () use ($send) {
            $this->now += 2;
            $send();
            return [];
        });
    }

    public function test_installed_sdk_probes_do_not_change_the_main_attempt_count(): void
    {
        $monitor = $this->monitor();
        if (class_exists(CompletedFutureArray::class)) {
            $this->exerciseRing($monitor);
        } else {
            $this->exerciseModern($monitor);
        }
        $this->assertCount(1, $this->events);
        $this->assertSame(2, $this->events[0]['attempts']);
        $this->assertSame(2, $this->events[0]['probes']);
        $this->assertSame(1, $this->events[0]['failed_probes']);
        $this->assertSame('timeout', $this->events[0]['retry_reason']);
        $this->assertSame(200, $this->events[0]['status']);
    }

    private function exerciseRing(RequestMonitor $monitor): void
    {
        $calls = [];
        $transport = new MonitoredRingHandler(function (array $request) use (&$calls) {
            $calls[] = $request['client'];
            return new CompletedFutureArray(count($calls) <= 2 ? [
                'error' => new RingConnectException('simulated'), 'curl' => ['errno' => 28],
            ] : ['status' => 200]);
        }, $monitor);
        $monitor->run('search', function () use ($transport) {
            $main = ['http_method' => 'POST', 'uri' => '/_search', 'client' => [
                'curl' => [CURLOPT_TIMEOUT_MS => 0, CURLOPT_PORT => 9200], 'verify' => false,
            ]];
            $this->assertInstanceOf(RingConnectException::class, $transport($main)->wait()['error']);
            $probe = ['never_retry' => true, 'timeout' => 1];
            $transport(['http_method' => 'HEAD', 'uri' => '/proxy/', 'client' => $probe + ['verbose' => true]])->wait();
            $transport(['http_method' => 'GET', 'uri' => '/proxy/_nodes/', 'client' => $probe])->wait();
            $this->now += 1.875;
            return $transport($main)->wait();
        });
        $this->assertSame([1.0, 0.25, 0.25, 0.125], array_column($calls, 'timeout'));
        $this->assertSame([0.5, 0.25, 0.25, 0.125], array_column($calls, 'connect_timeout'));
        $this->assertArrayNotHasKey(CURLOPT_TIMEOUT_MS, $calls[0]['curl']);
        $this->assertSame(9200, $calls[0]['curl'][CURLOPT_PORT]);
        $this->assertFalse($calls[0]['verify']);
    }

    private function exerciseModern(RequestMonitor $monitor): void
    {
        $http = PsrHttpClientFactory::forRequests(true, $monitor);
        $probe = PsrHttpClientFactory::make(false, monitor: $monitor);
        $request = new Request('GET', 'https://test.invalid/');
        $this->mockHttp($http, [new Response(504), new Response(200)]);
        $this->mockHttp($probe, [new Response(401), new Response(204)]);
        $monitor->run('info', static function () use ($http, $probe, $request) {
            $http->sendRequest($request);
            $probe->sendRequest($request->withMethod('HEAD'));
            $probe->sendRequest($request);
            $http->sendRequest($request);
            return [];
        });
    }
}
