<?php

namespace Lowell\EsQueryBuilder\Client;

use Elastic\Elasticsearch\Client as ModernClient;
use Elasticsearch\Client as LegacyClient;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\ClientCacheScope;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\Contracts\SqlClientInterface;

/**
 * Builds a version-aware EsClientInterface from hosts/auth or an existing vendor client.
 *
 * Cluster resilience (8.x and 9.x):
 * - read retries default to host count (failover across nodes)
 * - resurrect=true uses HEAD / ping to bring dead nodes back
 * - sniff_interval>0 refreshes node list via GET /_nodes/http
 *
 * Cluster resilience (7.17):
 * - setRetries + optional sniffOnStart / SniffingConnectionPool when available
 */
class EsClientFactory
{
    private const ADAPTERS = [
        7 => Elasticsearch7Adapter::class,
        8 => Elasticsearch8Adapter::class,
        9 => Elasticsearch9Adapter::class,
    ];

    /**
     * @param array{
     *     hosts?: list<string>,
     *     username?: string|null,
     *     password?: string|null,
     *     ssl_verification?: bool|string,
     *     retries?: int|string|null,
     *     node_pool?: array{
     *         resurrect?: bool|string,
     *         sniff_on_start?: bool|string,
     *         sniff_interval?: int
     *     }
     * } $config
     * @return EsClientInterface&DocumentClientInterface&IndexClientInterface&PointInTimeClientInterface&SqlClientInterface
     */
    public static function fromConfig(array $config): EsClientInterface
    {
        $hosts = array_values(array_filter($config['hosts'] ?? ['http://127.0.0.1:9200']));
        if ($hosts === []) {
            $hosts = ['http://127.0.0.1:9200'];
        }

        $username = $config['username'] ?? null;
        $password = $config['password'] ?? null;
        $sslVerification = filter_var($config['ssl_verification'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($sslVerification === null) {
            throw new InvalidArgumentException('ssl_verification must be a boolean.');
        }
        $nodePoolCfg = $config['node_pool'] ?? [];
        $retries = $config['retries'] ?? null;
        $retries = self::resolveRetries($retries === null || $retries === '' ? null : (int) $retries, $hosts);

        $adapter = self::adapterClass();
        if ($adapter === Elasticsearch7Adapter::class) {
            $sniffOnStart = filter_var($nodePoolCfg['sniff_on_start'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $client = self::buildV7($hosts, $username, $password, $sslVerification, $retries, $sniffOnStart);
        } else {
            $resurrect = filter_var($nodePoolCfg['resurrect'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $sniffInterval = (int) ($nodePoolCfg['sniff_interval'] ?? 0);
            $client = self::buildModern($hosts, $username, $password, $sslVerification, $retries, $resurrect, $sniffInterval);
        }

        $wrapped = new $adapter($client);
        ClientCacheScope::register($wrapped, $hosts, $username, $password);
        return $wrapped;
    }

    /**
     * Wrap an existing vendor client instance.
     */
    public static function wrap(object $client): EsClientInterface
    {
        if ($client instanceof EsClientInterface) {
            return $client;
        }

        $adapter = self::adapterClass($client);
        return new $adapter($client);
    }

    /** Read the SDK actually wrapped by this client, including its minor version. */
    public static function sdkVersion(EsClientInterface $client): ?string
    {
        $raw = $client->raw();
        return defined($raw::class . '::VERSION') && is_string($raw::VERSION) ? $raw::VERSION : null;
    }

    /** SDK major for the bundled adapters. Custom clients need not expose a vendor SDK. */
    public static function sdkMajor(EsClientInterface $client): ?int
    {
        foreach (self::ADAPTERS as $major => $adapter) {
            if ($client instanceof $adapter) {
                return $major;
            }
        }
        return null;
    }

    /**
     * 8.x / 9.x 共用类名。以实际加载的官方 Client::VERSION 分流，避免联网或依赖服务端版本。
     *
     * @return class-string<EsClientInterface>
     */
    private static function adapterClass(?object $client = null): string
    {
        foreach ([ModernClient::class, LegacyClient::class] as $sdk) {
            if ($client === null ? !class_exists($sdk) : !($client instanceof $sdk)) {
                continue;
            }

            $version = defined($sdk . '::VERSION') ? $sdk::VERSION : '';
            return self::adapterForVersion($version);
        }

        if ($client !== null) {
            throw new InvalidArgumentException('Unsupported Elasticsearch client instance: ' . get_class($client));
        }
        throw new InvalidArgumentException(
            'No elasticsearch-php client found. Install elasticsearch/elasticsearch ^7.17, ^8.0 or ^9.0.'
        );
    }

    /**
     * @internal
     * @return class-string<EsClientInterface>
     */
    public static function adapterForVersion(string $version): string
    {
        if (preg_match('/^v?(\d+)\.(\d+)\.\d+(?:[-+][0-9A-Za-z.-]+)?$/D', $version, $match)) {
            $major = (int) $match[1];
            if (isset(self::ADAPTERS[$major]) && ($major !== 7 || $match[2] === '17')) {
                return self::ADAPTERS[$major];
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Unsupported elasticsearch/elasticsearch SDK version "%s". Expected 7.17.x, 8.x or 9.x.',
            $version === '' ? 'unknown' : $version
        ));
    }

    /**
     * Default to one retry per seed host, preserving an explicit zero.
     *
     * @param list<string> $hosts
     */
    public static function resolveRetries(?int $retries, array $hosts): int
    {
        if ($retries === null || $retries < 0) {
            return max(count($hosts), 1);
        }
        return $retries;
    }

    private static function buildModern(
        array $hosts,
        ?string $username,
        ?string $password,
        bool $sslVerification,
        int $retries,
        bool $resurrect,
        int $sniffInterval
    ): ModernClient {
        $resurrectImpl = $resurrect
            ? new BasicAuthElasticsearchResurrect($username, $password, $sslVerification)
            : new \Elastic\Transport\NodePool\Resurrect\NoResurrect();

        if ($sniffInterval > 0) {
            $nodePool = new SniffingNodePool($resurrectImpl, $sniffInterval, $username, $password, $sslVerification);
        } else {
            $nodePool = new \Elastic\Transport\NodePool\SimpleNodePool(
                new \Elastic\Transport\NodePool\Selector\RoundRobin(),
                $resurrectImpl
            );
        }

        $builder = \Elastic\Elasticsearch\ClientBuilder::create()
            ->setHosts($hosts)
            ->setSSLVerification($sslVerification)
            ->setNodePool($nodePool);

        if ($username !== null && $password !== null) {
            $builder->setBasicAuthentication($username, $password);
        }

        $client = $builder->build();
        // 8.x / 9.x ClientBuilder 将 retries=0 当成未配置，构造后直接在 Transport 上设置。
        $client->getTransport()->setRetries($retries);
        return $client;
    }

    private static function buildV7(
        array $hosts,
        ?string $username,
        ?string $password,
        bool $sslVerification,
        int $retries,
        bool $sniffOnStart
    ): LegacyClient {
        $builder = \Elasticsearch\ClientBuilder::create()
            ->setHosts($hosts)
            ->setRetries($retries)
            ->setSSLVerification($sslVerification);

        if ($username !== null && $password !== null) {
            $builder->setBasicAuthentication($username, $password);
        }

        if ($sniffOnStart && method_exists($builder, 'setSniffOnStart')) {
            $builder->setSniffOnStart(true);
        }

        if ($sniffOnStart && class_exists(\Elasticsearch\ConnectionPool\SniffingConnectionPool::class)
            && method_exists($builder, 'setConnectionPool')) {
            $builder->setConnectionPool(\Elasticsearch\ConnectionPool\SniffingConnectionPool::class, []);
        }

        return $builder->build();
    }
}
