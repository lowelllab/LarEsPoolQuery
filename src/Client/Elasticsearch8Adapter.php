<?php

namespace Lowell\EsQueryBuilder\Client;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;

/**
 * Adapter for elasticsearch-php 8.x (Elastic\Elasticsearch\Client).
 * Normalizes ResponseInterface results to arrays for the query builder.
 */
class Elasticsearch8Adapter implements EsClientInterface
{
    /** @var object */
    private $client;

    public function __construct(object $client)
    {
        $this->client = $client;
    }

    public function info(): array
    {
        return $this->toArray($this->client->info());
    }

    public function search(array $params): array
    {
        return $this->toArray($this->client->search($params));
    }

    public function count(array $params): array
    {
        return $this->toArray($this->client->count($params));
    }

    public function get(array $params): array
    {
        return $this->toArray($this->client->get($params));
    }

    public function scroll(array $params): array
    {
        return $this->toArray($this->client->scroll($params));
    }

    public function clearScroll(array $params): array
    {
        return $this->toArray($this->client->clearScroll($params));
    }

    public function getMapping(array $params): array
    {
        return $this->toArray($this->client->indices()->getMapping($params));
    }

    public function raw(): object
    {
        return $this->client;
    }

    /**
     * @param mixed $response
     * @return array<string, mixed>
     */
    private function toArray($response): array
    {
        if (is_array($response)) {
            return $response;
        }

        if (is_object($response) && method_exists($response, 'asArray')) {
            return $response->asArray();
        }

        if (is_object($response) && method_exists($response, 'asString')) {
            $decoded = json_decode($response->asString(), true);
            return is_array($decoded) ? $decoded : [];
        }

        return (array) $response;
    }
}
