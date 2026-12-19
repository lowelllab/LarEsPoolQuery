<?php

declare(strict_types=1);

namespace Examples\Reindex;

/**
 * 物理索引创建 / settings / 删除（宿主伪代码骨架，非 autoload）。
 *
 * 宿主落地时注入 EsClientInterface::raw() 或官方 Client。
 */
final class IndexManager
{
    /** @param object $client 官方 ES Client（7.17/8/9） */
    public function __construct(
        private object $client,
    ) {
    }

    /**
     * @param array{settings?:array,mappings?:array} $body
     * @param array<string,mixed> $buildSettings 灌数期覆盖（replicas=0, refresh_interval=-1）
     */
    public function create(string $index, array $body, array $buildSettings): void
    {
        $settings = array_merge($body['settings'] ?? [], $buildSettings);
        $this->client->indices()->create([
            'index' => $index,
            'body' => [
                'settings' => $settings,
                'mappings' => $body['mappings'] ?? [],
            ],
        ]);
    }

    /** @param array<string,mixed> $settings */
    public function putSettings(string $index, array $settings): void
    {
        $this->client->indices()->putSettings([
            'index' => $index,
            'body' => ['settings' => $settings],
        ]);
    }

    public function refresh(string $index): void
    {
        $this->client->indices()->refresh(['index' => $index]);
    }

    public function delete(string $index): void
    {
        $this->client->indices()->delete(['index' => $index]);
    }

    /**
     * @return list<string>
     */
    public function listPhysicalIndexes(string $prefix): array
    {
        $response = $this->client->indices()->get(['index' => $prefix . '*']);

        return $this->sortedKeys($response);
    }

    /**
     * 带指定别名的索引（用于「历史成功索引」清理，避免误删失败排查用的索引）。
     *
     * @return list<string>
     */
    public function listIndexesWithAlias(string $alias): array
    {
        try {
            $response = $this->client->indices()->getAlias(['name' => $alias]);
        } catch (\Throwable) {
            return [];
        }

        return $this->sortedKeys($response);
    }

    /** @return list<string> */
    private function sortedKeys(mixed $response): array
    {
        $data = is_object($response) && method_exists($response, 'asArray')
            ? $response->asArray()
            : (array) $response;

        $names = array_keys($data);
        sort($names);

        return array_values($names);
    }
}
