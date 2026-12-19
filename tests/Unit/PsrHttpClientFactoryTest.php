<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use GuzzleHttp\Client;
use Lowell\EsQueryBuilder\Client\PsrHttpClientFactory;
use PHPUnit\Framework\TestCase;

class PsrHttpClientFactoryTest extends TestCase
{
    public function test_probe_client_preserves_tls_and_always_bounds_both_timeouts(): void
    {
        foreach ([[true, 0.0, 2.0], [false, 0.5, 0.5]] as [$verify, $requested, $effective]) {
            $client = PsrHttpClientFactory::make($verify, $requested);

            $this->assertInstanceOf(Client::class, $client);
            $this->assertSame($verify, $client->getConfig('verify'));
            $this->assertFalse($client->getConfig('http_errors'));
            $this->assertSame($effective, $client->getConfig('timeout'));
            $this->assertSame($effective, $client->getConfig('connect_timeout'));
        }
    }
}
