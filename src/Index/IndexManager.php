<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Index;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use Lowell\EsQueryBuilder\Support\WriteResponse;
use RuntimeException;
use stdClass;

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
        return $this->change($targets, fn () => $this->client->createIndex($params), creating: true);
    }

    public function delete(string $index): array
    {
        $targets = $this->physicalTargets($index);
        return $this->change($targets, fn () => $this->client->deleteIndex(['index' => $index]));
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
        $targets = $this->physicalTargets($index);
        return $this->change($targets, fn () => $this->client->putMapping(['index' => $index, 'body' => $mapping]));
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
        $targets = $this->physicalTargets($index);
        return $this->change($targets, fn () => $this->client->putSettings(['index' => $index, 'body' => $settings]));
    }

    /** 修改前记录别名，确保删除后仍可让相关查询和 mapping 缓存失效。 */
    private function physicalTargets(string $index): array
    {
        WriteGuard::target($index);
        $metadata = $this->client->getAlias(['index' => $index]);
        if (count($metadata) !== 1 || !is_array($metadata[$index]['aliases'] ?? null)) {
            throw new InvalidArgumentException("Expected one physical index named {$index}.");
        }
        return [$index, ...array_map('strval', array_keys($metadata[$index]['aliases']))];
    }

    private function change(array $targets, callable $request, bool $creating = false): array
    {
        try {
            $response = $request();
        } finally {
            // 集群状态更新超时仍可能已生效，不能继续复用旧缓存。
            if ($creating) {
                WriteCacheInvalidator::indexCreated($this->client, $targets, WriteResponse::acknowledged($response ?? []));
            } else {
                WriteCacheInvalidator::metadataChanged($this->client, ...$targets);
            }
        }
        if (!WriteResponse::acknowledged($response)) {
            throw new RuntimeException("Index change not acknowledged for {$targets[0]}. Check the cluster before retrying.");
        }
        if (!WriteResponse::shardsReady($response)) {
            throw new RuntimeException("Index {$targets[0]} was created but the requested shards are not ready.");
        }
        return $response;
    }
}
