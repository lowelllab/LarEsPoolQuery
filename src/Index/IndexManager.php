<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Index;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use Lowell\EsQueryBuilder\Support\WriteResponse;
use RuntimeException;
use stdClass;
use Throwable;

/** 管理明确命名的索引。删除和配置更新只接受单个物理索引。 */
final class IndexManager
{
    public function __construct(private readonly IndexClientInterface $client)
    {
    }

    public function exists(string $index): bool
    {
        WriteGuard::target($index);
        return $this->client->indexExists(['index' => $index]);
    }

    public function get(string $index): array
    {
        WriteGuard::target($index);
        return $this->client->getIndex(['index' => $index]);
    }

    /** @param array{settings?:array,mappings?:array,aliases?:array} $body */
    public function create(string $index, array $body = []): array
    {
        WriteGuard::target($index);
        $body = WriteGuard::options($body, ['settings', 'mappings', 'aliases']);
        foreach ($body as $key => $definition) {
            if (!is_array($definition) || ($definition !== [] && array_is_list($definition))) {
                throw new InvalidArgumentException("Index {$key} must be an object.");
            }
            if ($definition === []) {
                unset($body[$key]);
            }
        }

        $targets = [$index];
        foreach ($body['aliases'] ?? [] as $alias => $options) {
            WriteGuard::target((string) $alias);
            if (!is_array($options) && !$options instanceof stdClass) {
                throw new InvalidArgumentException('Alias options must be an object.');
            }
            $options = AliasManager::normalizeOptions((array) $options);
            // PHP 空数组序列化为 []，ES 的无选项别名要求 {}。
            $body['aliases'][$alias] = $options ?: new stdClass();
            $targets[] = (string) $alias;
        }

        $params = ['index' => $index];
        if ($body !== []) {
            $params['body'] = $body;
        }
        try {
            $response = $this->client->createIndex($params);
        } finally {
            WriteCacheInvalidator::indexCreated($this->client, $targets, WriteResponse::acknowledged($response ?? []));
        }
        return self::confirmed($index, $response);
    }

    public function delete(string $index): array
    {
        WriteGuard::target($index);
        $before = PhysicalIndex::resolve($this->client, $index);
        try {
            $response = $this->client->deleteIndex(['index' => $index]);
        } finally {
            // 删除后同名目标可能已经不存在或已被重建，只使用预检时取得的绑定。
            WriteCacheInvalidator::metadataChanged($this->client, $index, ...$before->aliases);
        }
        return self::confirmed($index, $response);
    }

    public function refresh(string $index): array
    {
        WriteGuard::target($index);
        $before = WriteCacheInvalidator::snapshot($this->client, $index);
        try {
            $response = $this->client->refreshIndex(['index' => $index]);
        } finally {
            WriteCacheInvalidator::invalidateSnapshot($this->client, $index, $before);
        }
        if (!WriteResponse::refreshed($response)) {
            throw new RuntimeException("Elasticsearch did not confirm a successful refresh for {$index}.");
        }
        ResponseGuard::assertComplete($response);
        return $response;
    }

    public function getMapping(string $index): array
    {
        WriteGuard::target($index);
        return $this->client->getMapping(['index' => $index]);
    }

    /** 传入无类型的 mapping，例如 ['properties' => ['sku' => ['type' => 'keyword']]]。 */
    public function putMapping(string $index, array $mapping): array
    {
        if (array_is_list($mapping)) {
            throw new InvalidArgumentException('Mapping must be a non-empty object.');
        }
        return $this->configure($index, fn () => $this->client->putMapping(['index' => $index, 'body' => $mapping]));
    }

    public function getSettings(string $index): array
    {
        WriteGuard::target($index);
        return $this->client->getSettings(['index' => $index]);
    }

    public function putSettings(string $index, array $settings): array
    {
        if (array_is_list($settings)) {
            throw new InvalidArgumentException('Settings must be a non-empty object.');
        }
        return $this->configure($index, fn () => $this->client->putSettings(['index' => $index, 'body' => $settings]));
    }

    private function configure(string $index, callable $request): array
    {
        WriteGuard::target($index);
        // 在第一次 getIndex 前读取版本，才能发现预检期间发生的别名往返。
        $version = WriteCacheInvalidator::bindingVersion($this->client, $index);
        $before = PhysicalIndex::resolve($this->client, $index);
        try {
            $response = $request();
        } finally {
            // 集群更新超时也可能生效。复查失败时保留原写入结果或异常。
            $after = null;
            if (ClientCache::hasCache($this->client)) {
                try {
                    $after = PhysicalIndex::resolve($this->client, $index);
                } catch (Throwable) {
                    // 下方轮换共享版本。无共享仓库的进程只清理本地映射。
                }
            }
            $targets = [$index, ...$before->aliases, ...($after->aliases ?? [])];
            if (!WriteResponse::acknowledged($response ?? []) || $before->uuid !== $after?->uuid
                || $version === null || $version !== WriteCacheInvalidator::bindingVersion($this->client, $index)) {
                $targets[] = WriteCacheInvalidator::TOPOLOGY;
            }
            WriteCacheInvalidator::metadataChanged($this->client, ...$targets);
        }
        return self::confirmed($index, $response);
    }

    private static function confirmed(string $index, array $response): array
    {
        if (!WriteResponse::acknowledged($response)) {
            throw new RuntimeException("Index change not acknowledged for {$index}. Check the cluster before retrying.");
        }
        if (!WriteResponse::shardsReady($response)) {
            throw new RuntimeException("Index {$index} was created but the requested shards are not ready.");
        }
        return $response;
    }
}
