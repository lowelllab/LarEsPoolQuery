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
    use MonitorsRequests;
    use ValidatesResponses;
    use SupportsAdvancedOperations;
    use SupportsWriteOperations;

    public function info(): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->client->info());
    }

    public function search(array $params): array
    {
        if (isset($params['scroll'])) {
            return $this->execute(__FUNCTION__, fn () => $this->sendOnce('search', $params), $params['body'] ?? null);
        }
        return $this->execute(__FUNCTION__, fn () => $this->client->search($params), $params['body'] ?? null);
    }

    public function count(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->client->count($params), $params['body'] ?? null);
    }

    public function get(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->client->get($params));
    }

    public function getMapping(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->client->indices()->getMapping($params));
    }
}
