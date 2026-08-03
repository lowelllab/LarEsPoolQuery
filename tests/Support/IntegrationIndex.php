<?php

namespace Lowell\EsQueryBuilder\Tests\Support;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;

class IntegrationIndex
{
    public function __construct(
        private EsClientInterface $client,
        private string $index
    ) {
    }

    public function name(): string
    {
        return $this->index;
    }

    public function recreate(): void
    {
        $raw = $this->client->raw();
        try {
            $raw->indices()->delete(['index' => $this->index]);
        } catch (\Throwable $e) {
            // ignore missing
        }

        $raw->indices()->create([
            'index' => $this->index,
            'body' => [
                'settings' => [
                    'number_of_shards' => 1,
                    'number_of_replicas' => 0,
                ],
                'mappings' => [
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'uniqid' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => ['type' => 'keyword'],
                            ],
                        ],
                        'name_cn' => ['type' => 'text'],
                        'status' => ['type' => 'integer'],
                        'group' => ['type' => 'keyword'],
                    ],
                ],
            ],
        ]);
    }

    /**
     * @param list<array<string, mixed>> $docs
     */
    public function bulkIndex(array $docs): void
    {
        $raw = $this->client->raw();
        $body = [];
        foreach ($docs as $i => $doc) {
            $body[] = ['index' => ['_index' => $this->index, '_id' => (string) ($doc['id'] ?? ($i + 1))]];
            $body[] = $doc;
        }
        $raw->bulk(['body' => $body, 'refresh' => true]);
    }

    public function delete(): void
    {
        try {
            $this->client->raw()->indices()->delete(['index' => $this->index]);
        } catch (\Throwable $e) {
            // ignore
        }
    }
}
