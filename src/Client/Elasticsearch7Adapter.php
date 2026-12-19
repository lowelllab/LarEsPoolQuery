<?php

namespace Lowell\EsQueryBuilder\Client;

use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\Contracts\SqlClientInterface;

/**
 * Adapter for elasticsearch-php 7.17 (Elasticsearch\Client).
 */
class Elasticsearch7Adapter implements EsClientInterface, DocumentClientInterface, IndexClientInterface,
    PointInTimeClientInterface, SqlClientInterface
{
    use ValidatesResponses;
    use SupportsAdvancedOperations;
    use SupportsWriteOperations;

    /** @var object */
    private $client;

    public function __construct(object $client)
    {
        $this->client = $client;
    }

    public function info(): array
    {
        return $this->client->info();
    }

    public function search(array $params): array
    {
        return $this->client->search($params);
    }

    public function count(array $params): array
    {
        return $this->client->count($params);
    }

    public function get(array $params): array
    {
        return $this->client->get($params);
    }

    public function scroll(array $params): array
    {
        return $this->client->scroll($params);
    }

    public function clearScroll(array $params): array
    {
        return $this->client->clearScroll($params);
    }

    public function getMapping(array $params): array
    {
        return $this->client->indices()->getMapping($params);
    }

    public function raw(): object
    {
        return $this->client;
    }
}
