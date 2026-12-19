<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\Capabilities;
use Lowell\EsQueryBuilder\Advanced\EsFeature;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Advanced\QueryLanguages;
use Lowell\EsQueryBuilder\Advanced\UnsupportedFeatureException;
use Lowell\EsQueryBuilder\Advanced\VectorSearch;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class CapabilitiesTest extends TestCase
{
    #[TestWith(['7.17.29', '7', []])]
    #[TestWith(['8.3.2', '8', []])]
    #[TestWith(['8.4.0', '8', ['knn_search']])]
    #[TestWith(['8.10.4', '8', ['knn_search']])]
    #[TestWith(['8.11.0', '8', ['knn_search', 'esql']])]
    #[TestWith(['8.14.1', '8', ['knn_search', 'esql']])]
    #[TestWith(['8.15.0', '8', ['knn_search', 'esql', 'semantic_search']])]
    #[TestWith(['8.19.0', '8.10', ['knn_search']])]
    #[TestWith(['9.0.0', '9', ['knn_search', 'esql', 'semantic_search']])]
    #[TestWith(['9.1.0', '9', ['knn_search', 'esql', 'semantic_search', 'esql_fork']])]
    public function test_both_server_and_loaded_sdk_must_support_the_feature(string $server, string $sdk, array $extra): void
    {
        $client = match ($sdk) {
            '7' => new Elasticsearch7Adapter(new class { public const VERSION = '7.17.3'; }),
            '8.10' => new Elasticsearch8Adapter(new class { public const VERSION = '8.10.0'; }),
            '8' => new Elasticsearch8Adapter(new class { public const VERSION = 'v8.19.1'; }),
            '9' => new Elasticsearch9Adapter(new class { public const VERSION = '9.6.1'; }),
        };
        $caps = new Capabilities($client, ['semantic_search' => true], ['version' => ['number' => $server]]);
        $expected = ['es_sql', 'point_in_time', 'vector_script_score', ...$extra];
        foreach (EsFeature::cases() as $feature) {
            $this->assertSame(in_array($feature->value, $expected, true), $caps->supports($feature), $feature->value);
        }
    }

    #[TestWith(['9.0.0', 'default'])]
    #[TestWith(['8.19.0', 'serverless'])]
    #[TestWith(['8.19.0', 'oss'])]
    #[TestWith(['unknown', 'default'])]
    #[TestWith(['10.0.0', 'default'])]
    public function test_unverified_deployments_do_not_send_advanced_requests(string $server, string $flavor): void
    {
        $client = new Elasticsearch8Adapter(new class { public const VERSION = '8.19.0'; });
        $caps = new Capabilities($client, ['knn_search' => true], [
            'version' => ['number' => $server, 'build_flavor' => $flavor],
        ]);
        $this->assertFalse($caps->supports('knn_search'));
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('knn_search');
        (new VectorSearch($client, $caps))->knn('items', 'vec', [1, 2]);
    }

    public function test_checks_are_lazy_and_reuse_the_same_info_response(): void
    {
        $raw = new class {
            public const VERSION = '9.6.1';
            public int $probes = 0;

            public function info(): array
            {
                ++$this->probes;
                return ['version' => ['number' => '9.6.0']];
            }
        };
        $client = new Elasticsearch9Adapter($raw);
        $caps = new Capabilities($client, ['esql' => 'false']);
        $this->assertFalse($caps->supports('unknown'));
        $this->assertFalse($caps->supports('esql_fork'));
        $this->assertFalse($caps->supports('semantic_search'));
        $this->assertSame(0, $raw->probes);
        $this->assertTrue($caps->supports('point_in_time'));
        $this->assertTrue($caps->supports('knn_search'));
        $this->assertSame(1, $raw->probes);
        $this->expectException(UnsupportedFeatureException::class);
        $caps->assertSupports('unknown');
    }

    public function test_connection_failure_is_not_cached_as_unsupported(): void
    {
        $client = $this->createMock(EsClientInterface::class);
        $client->expects($this->once())->method('info')->willThrowException(new RuntimeException('offline'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('offline');
        (new Capabilities($client))->supports('knn_search');
    }

    public function test_query_clients_without_advanced_endpoints_still_resolve_without_network_requests(): void
    {
        $client = new FakeEsClient();
        $this->app->instance(EsClientInterface::class, $client);
        foreach ([QueryLanguages::class, PointInTime::class, VectorSearch::class] as $type) {
            $this->assertInstanceOf($type, $this->app->make($type));
        }
        $caps = $this->app->make(CapabilitiesInterface::class);
        $this->assertFalse($caps->supports('esql'));
        $this->assertFalse($caps->supports('point_in_time'));
        $this->assertFalse($caps->supports('es_sql'));
        $this->assertSame([], $client->calls);
        $builder = new QueryBuilder($client, 'products');
        $this->assertFalse($builder->capabilities()->supports('knn_search'));
        $this->assertCount(1, array_filter($client->calls, fn ($call) => $call['method'] === 'info'));
    }

    #[TestWith([['knn' => true]])]
    #[TestWith([['semantic_search' => 'maybe']])]
    public function test_invalid_deployment_settings_are_rejected(array $features): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Capabilities(new FakeEsClient(), $features);
    }

    public function test_modern_adapter_rejects_sdk_without_esql_namespace(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        (new Elasticsearch8Adapter(new \stdClass()))->esqlQuery(['body' => ['query' => 'ROW a=1']]);
    }

    public function test_both_query_entry_points_respect_the_host_capability_policy(): void
    {
        $policy = $this->createMock(CapabilitiesInterface::class);
        $this->app->instance(CapabilitiesInterface::class, $policy);
        $this->app->instance(EsClientInterface::class, new FakeEsClient());
        foreach ([QueryBuilder::class, EsQueryBuilderIntegrated::class] as $builder) {
            $this->assertSame($policy, $this->app->make($builder)->capabilities());
        }
    }

    public function test_pit_keeps_custom_filters_and_snapshots_fields_at_iterator_creation(): void
    {
        $client = $this->createMockForIntersectionOfInterfaces([EsClientInterface::class, PointInTimeClientInterface::class]);
        $client->expects($this->once())->method('openPointInTime')
            ->with(['index' => 'catalog', 'keep_alive' => '1m'])->willReturn(['id' => 'first']);
        $client->expects($this->once())->method('search')->willReturnCallback(function (array $request): array {
            $this->assertSame(['term' => ['tenant' => 5]], $request['body']['query']['bool']['filter'][0]);
            $this->assertSame(['name'], $request['body']['_source']);
            return ['pit_id' => 'latest', 'hits' => ['hits' => [
                ['_id' => '1', 'sort' => [1], '_source' => ['name' => 'old']],
            ]]];
        });
        $client->expects($this->once())->method('closePointInTime')
            ->with(['body' => ['id' => 'latest']])->willReturn(['succeeded' => true]);
        $policy = $this->createMock(CapabilitiesInterface::class);
        $policy->expects($this->once())->method('assertSupports')->with(EsFeature::POINT_IN_TIME);
        $builder = new class($client, 'catalog', ['skip_bootstrap' => true, 'capabilities' => $policy]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['query']['bool']['filter'][] = ['term' => ['tenant' => 5]];
                return $params;
            }
        };
        $iterator = $builder->select('name as label')->pitIterator();
        $builder->switchIndex('other')->select('sku');
        $this->assertSame('old', iterator_to_array($iterator)[0]['label']);
    }

    public function test_pit_does_not_silently_discard_custom_routing(): void
    {
        $builder = new class(new FakeEsClient(), 'items', ['skip_bootstrap' => true]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                return parent::buildParams($count) + ['routing' => 'tenant-1'];
            }
        };
        $this->expectException(InvalidArgumentException::class);
        iterator_to_array($builder->pitIterator());
    }

    public function test_pit_rejects_conflicting_builder_options_before_accessing_the_cluster(): void
    {
        $client = new FakeEsClient();
        $builder = new QueryBuilder($client, 'items', ['skip_bootstrap' => true]);
        $this->expectException(InvalidArgumentException::class);
        iterator_to_array($builder->skip(1)->pitIterator());
    }
}
