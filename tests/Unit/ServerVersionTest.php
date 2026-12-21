<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Log;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;

class ServerVersionTest extends TestCase
{
    public function test_major_mismatch_warns_without_an_extra_info_call_or_blocking_a_rolling_upgrade(): void
    {
        $raw = new class extends FakeEsClient {
            public function info(): array
            {
                parent::info();
                return ['version' => ['number' => '9.0.0']];
            }
        };
        Log::shouldReceive('warning')->once()->with(
            'Elasticsearch PHP client and server major versions differ',
            ['client_major' => 8, 'server_version' => '9.0.0']
        );

        $query = new EsQueryBuilderIntegrated(new Elasticsearch8Adapter($raw), 'test_index');
        $this->assertTrue($query->getHealth());
        $this->assertSame(1, array_count_values(array_column($raw->calls, 'method'))['info']);
        $this->assertSame(1, array_count_values(array_column($raw->calls, 'method'))['getMapping']);
    }

    public function test_custom_client_does_not_inherit_the_installed_sdk_version(): void
    {
        Log::shouldReceive('warning')->never();
        $query = new EsQueryBuilderIntegrated(new FakeEsClient(), 'test_index');
        $this->assertTrue($query->getHealth());
    }

    public function test_explicit_expected_version_still_warns_for_a_minor_difference(): void
    {
        Log::shouldReceive('warning')->once()->with('ES version mismatch', [
            'expected' => '8.15.3', 'actual' => '8.12.2',
        ]);
        $query = new EsQueryBuilderIntegrated(new Elasticsearch8Adapter(new FakeEsClient()), 'test_index', [
            'expected_version' => '8.15.3',
        ]);
        $this->assertTrue($query->getHealth());
    }
}
