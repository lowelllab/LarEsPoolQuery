<?php

namespace Lowell\EsQueryBuilder\Client;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;

/**
 * Builds a version-aware EsClientInterface from hosts/auth or an existing vendor client.
 *
 * Cluster resilience (8.x):
 * - retries default to host count (failover across nodes)
 * - resurrect=true uses HEAD / ping to bring dead nodes back
 * - sniff_interval>0 refreshes node list via GET /_nodes/http
 *
 * Cluster resilience (7.x):
 * - setRetries + optional sniffOnStart / SniffingConnectionPool when available
 */
class EsClientFactory
{
    /**
     * @param array{
     *     hosts?: list<string>,
     *     username?: string|null,
     *     password?: string|null,
     *     ssl_verification?: bool,
     *     retries?: int|null,
     *     node_pool?: array{
     *         resurrect?: bool,
     *         sniff_on_start?: bool,
     *         sniff_interval?: int
     *     }
     * } $config
     */
    public static function fromConfig(array $config): EsClientInterface
    {
        $hosts = array_values(array_filter($config['hosts'] ?? ['http://127.0.0.1:9200']));
        if ($hosts === []) {
            $hosts = ['http://127.0.0.1:9200'];
        }

        $username = $config['username'] ?? null;
        $password = $config['password'] ?? null;
        $sslVerification = $config['ssl_verification'] ?? true;
        $nodePoolCfg = $config['node_pool'] ?? [];
        $resurrect = (bool) ($nodePoolCfg['resurrect'] ?? true);
        $sniffOnStart = (bool) ($nodePoolCfg['sniff_on_start'] ?? false);
        $sniffInterval = (int) ($nodePoolCfg['sniff_interval'] ?? 0);

        $retries = $config['retries'] ?? null;
        if ($retries === null || $retries === '' || (int) $retries < 0) {
            $retries = max(count($hosts), 1);
        } else {
            $retries = (int) $retries;
        }

        if (class_exists(\Elastic\Elasticsearch\ClientBuilder::class)) {
            return self::buildV8($hosts, $username, $password, $sslVerification, $retries, $resurrect, $sniffInterval);
        }

        if (class_exists(\Elasticsearch\ClientBuilder::class)) {
            return self::buildV7($hosts, $username, $password, $sslVerification, $retries, $sniffOnStart);
        }

        throw new InvalidArgumentException(
            'No elasticsearch-php client found. Install elasticsearch/elasticsearch ^7.17 or ^8.0.'
        );
    }

    /**
     * Wrap an existing vendor client instance.
     */
    public static function wrap(object $client): EsClientInterface
    {
        if ($client instanceof EsClientInterface) {
            return $client;
        }

        if (class_exists(\Elastic\Elasticsearch\Client::class) && $client instanceof \Elastic\Elasticsearch\Client) {
            return new Elasticsearch8Adapter($client);
        }

        if (class_exists(\Elasticsearch\Client::class) && $client instanceof \Elasticsearch\Client) {
            return new Elasticsearch7Adapter($client);
        }

        throw new InvalidArgumentException('Unsupported Elasticsearch client instance: ' . get_class($client));
    }

    /**
     * Resolve retries the same way as fromConfig (for tests/docs).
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

    private static function buildV8(
        array $hosts,
        ?string $username,
        ?string $password,
        bool $sslVerification,
        int $retries,
        bool $resurrect,
        int $sniffInterval
    ): EsClientInterface {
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
            ->setRetries($retries)
            ->setSSLVerification($sslVerification)
            ->setNodePool($nodePool);

        if ($username !== null && $password !== null) {
            $builder->setBasicAuthentication($username, $password);
        }

        return new Elasticsearch8Adapter($builder->build());
    }

    private static function buildV7(
        array $hosts,
        ?string $username,
        ?string $password,
        bool $sslVerification,
        int $retries,
        bool $sniffOnStart
    ): EsClientInterface {
        $builder = \Elasticsearch\ClientBuilder::create()
            ->setHosts($hosts)
            ->setRetries($retries)
            ->setSSLVerification($sslVerification);

        if ($username !== null && $password !== null && method_exists($builder, 'setBasicAuthentication')) {
            $builder->setBasicAuthentication($username, $password);
        }

        if ($sniffOnStart && method_exists($builder, 'setSniffOnStart')) {
            $builder->setSniffOnStart(true);
        }

        if ($sniffOnStart && class_exists(\Elasticsearch\ConnectionPool\SniffingConnectionPool::class)
            && method_exists($builder, 'setConnectionPool')) {
            $builder->setConnectionPool(\Elasticsearch\ConnectionPool\SniffingConnectionPool::class, []);
        }

        return new Elasticsearch7Adapter($builder->build());
    }
}
