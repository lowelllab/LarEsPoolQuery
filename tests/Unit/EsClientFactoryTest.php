<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Composer\InstalledVersions;
use Elastic\Transport\NodePool\Resurrect\NoResurrect;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Client\SniffingNodePool;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class EsClientFactoryTest extends TestCase
{
    public static function invalidRetries(): array
    {
        return [['3s'], ['1.5'], ['1e2'], [false], [true], [1.0], [[]], [PHP_INT_MAX . '0']];
    }

    #[DataProvider('invalidRetries')]
    public function test_invalid_retries_fail_instead_of_silently_changing_the_retry_policy(mixed $retries): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('retries');
        EsClientFactory::fromConfig(['retries' => $retries]);
    }

    public function test_each_installed_transport_preserves_explicit_zero_and_the_host_count_default(): void
    {
        foreach ([null, '', -1, '-1', 0, '0', 1, '3'] as $retries) {
            $client = EsClientFactory::fromConfig([
                'hosts' => ['http://first.invalid:9200', 'http://second.invalid:9200'],
                'retries' => $retries,
            ])->raw();
            $expected = in_array($retries, [null, '', -1, '-1'], true) ? 2 : (int) $retries;
            $this->assertSame($expected, method_exists($client, 'getTransport')
                ? $client->getTransport()->getRetries()
                : $client->transport->retries);
        }
    }

    public function test_resolve_retries_defaults_to_host_count(): void
    {
        $this->assertSame(3, EsClientFactory::resolveRetries(null, ['a', 'b', 'c']));
        $this->assertSame(2, EsClientFactory::resolveRetries(2, ['a', 'b', 'c']));
        $this->assertSame(1, EsClientFactory::resolveRetries(null, []));
        $this->assertSame(2, EsClientFactory::resolveRetries(-1, ['a', 'b']));
        $this->assertSame(0, EsClientFactory::resolveRetries(0, ['a', 'b']));
    }

    public static function supportedVersions(): array
    {
        return [
            ['7.17.3', Elasticsearch7Adapter::class, 7],
            ['8.0.0', Elasticsearch8Adapter::class, 8],
            ['v8.19.0', Elasticsearch8Adapter::class, 8],
            ['9.0.0', Elasticsearch9Adapter::class, 9],
            ['9.5.0-SNAPSHOT', Elasticsearch9Adapter::class, 9],
        ];
    }

    #[DataProvider('supportedVersions')]
    public function test_supported_sdk_versions_select_distinct_adapters(string $version, string $adapter, int $major): void
    {
        $this->assertSame($adapter, EsClientFactory::adapterForVersion($version));
        $this->assertSame($major, EsClientFactory::sdkMajor(new $adapter(new \stdClass())));
    }

    public static function unsupportedVersions(): array
    {
        return [[''], ['dev-main'], ['7.16.3'], ['7.18.0'], ['9.5.invalid'], ['10.0.0']];
    }

    #[DataProvider('unsupportedVersions')]
    public function test_unknown_and_unsupported_sdk_versions_are_rejected(string $version): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected 7.17.x, 8.x or 9.x');
        EsClientFactory::adapterForVersion($version);
    }

    public function test_from_config_and_wrap_match_the_installed_composer_package_without_io(): void
    {
        $major = (int) InstalledVersions::getVersion('elasticsearch/elasticsearch');
        $adapter = match ($major) {
            7 => Elasticsearch7Adapter::class,
            8 => Elasticsearch8Adapter::class,
            9 => Elasticsearch9Adapter::class,
        };

        $client = EsClientFactory::fromConfig([
            'hosts' => ['http://es.invalid:9200'],
            'username' => 'elastic',
            'password' => 'test',
            'node_pool' => ['sniff_on_start' => 'false'],
        ]);
        $this->assertSame($adapter, $client::class);
        $this->assertSame($major, EsClientFactory::sdkMajor($client));
        $wrapped = EsClientFactory::wrap($client->raw());
        $this->assertSame($adapter, $wrapped::class);
        $this->assertSame($client->raw(), $wrapped->raw());
        $this->assertSame($client, EsClientFactory::wrap($client));
    }

    public function test_custom_clients_pass_through_without_sdk_detection(): void
    {
        $client = new FakeEsClient();
        $this->assertSame($client, EsClientFactory::wrap($client));
        $this->assertNull(EsClientFactory::sdkMajor($client));
        $this->assertSame([], $client->calls);
    }

    public function test_wrap_rejects_an_unknown_client_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported Elasticsearch client instance');
        EsClientFactory::wrap(new \stdClass());
    }

    public function test_invalid_tls_setting_cannot_silently_disable_verification(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ssl_verification');
        EsClientFactory::fromConfig(['ssl_verification' => 'ture']);
    }

    public function test_modern_transport_honours_node_pool_flags_and_retry_count(): void
    {
        if ((int) InstalledVersions::getVersion('elasticsearch/elasticsearch') === 7) {
            $this->markTestSkipped('The 7.17 client has a different connection pool.');
        }
        $client = EsClientFactory::fromConfig([
            'hosts' => ['http://es1.invalid:9200', 'http://es2.invalid:9200'],
            'ssl_verification' => 'false',
            'retries' => '',
            'node_pool' => [
                'resurrect' => 'false',
                'sniff_interval' => 30,
                'sniff_max_hosts' => '8',
                'sniff_timeout' => '0.25',
            ],
        ]);

        $transport = $client->raw()->getTransport();
        $this->assertSame(2, $transport->getRetries());
        $pool = $transport->getNodePool();
        $this->assertInstanceOf(SniffingNodePool::class, $pool);
        $this->assertInstanceOf(NoResurrect::class, (new ReflectionProperty($pool, 'resurrect'))->getValue($pool));
        $this->assertFalse((new ReflectionProperty($pool, 'sslVerification'))->getValue($pool));
        $this->assertSame(8, (new ReflectionProperty($pool, 'maxHosts'))->getValue($pool));
        $this->assertSame(0.25, (new ReflectionProperty($pool, 'sniffTimeout'))->getValue($pool));

        $noRetries = EsClientFactory::fromConfig(['retries' => '0']);
        $this->assertSame(0, $noRetries->raw()->getTransport()->getRetries());
    }
}
