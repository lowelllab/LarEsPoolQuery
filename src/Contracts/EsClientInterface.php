<?php

namespace Lowell\EsQueryBuilder\Contracts;

/**
 * Normalized Elasticsearch client surface used by EsQueryBuilderIntegrated.
 * Adapters wrap elasticsearch-php 7.17, 8.x or 9.x and normalize API responses to arrays.
 */
interface EsClientInterface
{
    /**
     * Cluster info (GET /).
     *
     * @return array<string, mixed>
     */
    public function info(): array;

    /**
     * Search API.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function search(array $params): array;

    /**
     * Count API.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function count(array $params): array;

    /**
     * Get document by id.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function get(array $params): array;

    /**
     * Scroll API.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function scroll(array $params): array;

    /**
     * Clear scroll context.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function clearScroll(array $params): array;

    /**
     * Index mapping (indices.get_mapping).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getMapping(array $params): array;

    /**
     * Underlying vendor client instance (7.17, 8.x or 9.x).
     */
    public function raw(): object;
}
