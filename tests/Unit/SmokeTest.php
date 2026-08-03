<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;

class SmokeTest extends TestCase
{
    public function test_builder_constructs_with_fake_client_and_skip_bootstrap(): void
    {
        $client = new FakeEsClient();
        $builder = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => false,
        ]);

        $this->assertSame('test_index', $builder->getCurrentIndex());
        $this->assertStringContainsString('"bool"', $builder->toSql());
    }
}
