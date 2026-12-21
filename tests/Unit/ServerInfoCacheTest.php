<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Fiber;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\Capabilities;
use Lowell\EsQueryBuilder\Cache\ClientCacheScope;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use WeakReference;

final class ServerInfoCacheTest extends TestCase
{
    private function client(): FakeEsClient
    {
        return new class extends FakeEsClient {
            public const VERSION = '8.19.0';
            public bool $offline = false;
            public string $uuid = 'cluster-one';
            public string $version = '8.19.0';
            public int $probes = 0;
            public bool $delay = false;

            public function info(): array
            {
                ++$this->probes;
                if ($this->offline) {
                    throw new RuntimeException('offline');
                }
                $response = ['cluster_uuid' => $this->uuid, 'version' => ['number' => $this->version]];
                if ($this->delay) {
                    Fiber::suspend();
                }
                return $response;
            }

            public function search(array $params): array
            {
                parent::search($params);
                return ['hits' => ['hits' => [['_id' => $this->uuid]]]];
            }
        };
    }

    public function test_reuse_requires_a_stable_client_scope_and_credentials_and_does_not_pin_objects(): void
    {
        $client = $this->client();
        new QueryBuilder($client, 'test_index');
        new QueryBuilder($client, 'test_index');
        $this->assertSame(2, $client->probes);
        ClientCacheScope::register($client, ['one'], 'user', 'first');
        new QueryBuilder($client, 'test_index');
        new EsQueryBuilderIntegrated($client, 'other');
        $this->assertSame(3, $client->probes);
        new QueryBuilder($client, 'test_index', ['cache_scope' => 'another']);
        $this->assertSame(4, $client->probes);
        ClientCacheScope::register($client, ['one'], 'user', 'second');
        new QueryBuilder($client, 'test_index', ['cache_scope' => 'another']);
        $this->assertSame(5, $client->probes);
        $other = $this->client();
        ClientCacheScope::register($other, ['one'], 'user', 'second');
        new QueryBuilder($other, 'test_index', ['cache_scope' => 'another']);
        $this->assertSame(1, $other->probes);
        $ref = WeakReference::create($other);
        unset($other);
        $this->assertNull($ref->get());
    }

    public function test_expiry_uses_the_shorter_ttl_and_zero_forces_a_new_probe(): void
    {
        $client = $this->client();
        config(['elasticsearch.query_builder.server_info_ttl' => '1']);
        new QueryBuilder($client, 'test_index');
        new QueryBuilder($client, 'test_index', ['server_info_ttl' => 60]);
        $this->assertSame(1, $client->probes);
        usleep(1_010_000);
        new QueryBuilder($client, 'test_index', ['server_info_ttl' => 60]);
        $this->assertSame(2, $client->probes);
        new QueryBuilder($client, 'test_index', ['server_info_ttl' => '0']);
        new QueryBuilder($client, 'test_index');
        $this->assertSame(4, $client->probes);
    }

    public function test_health_probe_refreshes_cluster_identity_and_existing_capabilities_and_clears_failures(): void
    {
        $client = $this->client();
        $caps = new Capabilities($client);
        $new = fn () => new QueryBuilder($client, 'test_index', [
            'server_info_ttl' => 60, 'cache_enabled' => true, 'capabilities' => $caps,
        ]);
        $query = $new();
        $this->assertTrue($query->capabilities()->supports('knn_search'));
        $this->assertSame('cluster-one', $query->get()->first()['_id']);
        $this->assertSame('cluster-one', $new()->get()->first()['_id']);
        $this->assertSame(['getMapping', 'search'], array_column($client->calls, 'method'));
        $client->uuid = 'cluster-two';
        $client->version = '7.17.29';
        $this->assertTrue($query->checkESHealth());
        $this->assertFalse($caps->supports('knn_search'));
        $this->assertSame('cluster-two', $query->get()->first()['_id']);
        $this->assertSame('cluster-two', $new()->get()->first()['_id']);
        $this->assertSame(['getMapping', 'search', 'getMapping', 'search'], array_column($client->calls, 'method'));
        $this->assertSame(2, $client->probes);

        $client->offline = true;
        $this->assertFalse($query->checkESHealth());
        $this->assertFalse($query->getHealth());
        $client->uuid = 'cluster-three';
        $this->assertSame('cluster-three', $query->get()->first()['_id']);
        $this->assertFalse($new()->getHealth());
        $this->assertSame(4, $client->probes);
        $client->offline = false;
        $client->version = '8.19.0';
        $this->assertTrue($caps->supports('knn_search'));
        $this->assertTrue($new()->getHealth());
        $this->assertSame(6, $client->probes);
    }

    public function test_late_response_cannot_overwrite_a_newer_refresh(): void
    {
        $client = $this->client();
        $caps = new Capabilities($client);
        $make = fn () => new QueryBuilder($client, 'test_index', [
            'server_info_ttl' => 60, 'capabilities' => $caps,
        ]);
        $client->delay = true;
        $fiber = new Fiber($make);
        $fiber->start();
        $client->delay = false;
        $client->version = '7.17.29';
        $this->assertFalse($make()->capabilities()->supports('knn_search'));
        $fiber->resume();
        $this->assertFalse($caps->supports('knn_search'));
        $this->assertFalse($make()->capabilities()->supports('knn_search'));
        $this->assertSame(2, $client->probes);
    }

    #[TestWith(['_na_', '8.19.0'])]
    #[TestWith(['', '8.19.0'])]
    #[TestWith(['cluster', ''])]
    #[TestWith(['cluster', 'unknown'])]
    public function test_incomplete_or_invalid_info_is_never_reused(string $uuid, string $version): void
    {
        $client = $this->client();
        $client->uuid = $uuid;
        $client->version = $version;
        ClientCacheScope::register($client, ['one'], null, null);
        $this->assertFalse((new QueryBuilder($client, 'test_index'))->getHealth());
        $this->assertFalse((new QueryBuilder($client, 'test_index'))->getHealth());
        $this->assertSame(2, $client->probes);
    }

    #[TestWith([-1])]
    #[TestWith([true])]
    #[TestWith(['1m'])]
    public function test_invalid_ttl_is_rejected_before_io(mixed $ttl): void
    {
        $client = $this->client();
        $this->expectException(InvalidArgumentException::class);
        try {
            new QueryBuilder($client, 'test_index', ['server_info_ttl' => $ttl]);
        } finally {
            $this->assertSame(0, $client->probes);
        }
    }
}
