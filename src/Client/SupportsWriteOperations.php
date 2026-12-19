<?php

namespace Lowell\EsQueryBuilder\Client;

use Throwable;
use UnexpectedValueException;

/**
 * 7.17、8 和 9 使用相同的端点名，文档和索引的同名端点按命名空间区分。
 * @internal
 */
trait SupportsWriteOperations
{
    public function index(array $params): array
    {
        return $this->requireResponse($this->client->index($params));
    }

    public function create(array $params): array
    {
        return $this->requireResponse($this->client->create($params));
    }

    public function exists(array $params): bool
    {
        return $this->checkExistence(fn () => $this->client->exists($params));
    }

    public function update(array $params): array
    {
        return $this->requireResponse($this->client->update($params));
    }

    public function delete(array $params): array
    {
        return $this->requireResponse($this->client->delete($params));
    }

    public function updateByQuery(array $params): array
    {
        return $this->requireResponse($this->client->updateByQuery($params));
    }

    public function deleteByQuery(array $params): array
    {
        return $this->requireResponse($this->client->deleteByQuery($params));
    }

    public function bulk(array $params): array
    {
        return $this->requireResponse($this->client->bulk($params));
    }

    public function indexExists(array $params): bool
    {
        return $this->checkExistence(fn () => $this->client->indices()->exists($params));
    }

    public function createIndex(array $params): array
    {
        return $this->requireResponse($this->client->indices()->create($params));
    }

    public function getIndex(array $params): array
    {
        return $this->requireResponse($this->client->indices()->get($params));
    }

    public function deleteIndex(array $params): array
    {
        return $this->requireResponse($this->client->indices()->delete($params));
    }

    public function refreshIndex(array $params): array
    {
        return $this->requireResponse($this->client->indices()->refresh($params));
    }

    public function putMapping(array $params): array
    {
        return $this->requireResponse($this->client->indices()->putMapping($params));
    }

    public function getSettings(array $params): array
    {
        return $this->requireResponse($this->client->indices()->getSettings($params));
    }

    public function putSettings(array $params): array
    {
        return $this->requireResponse($this->client->indices()->putSettings($params));
    }

    public function aliasExists(array $params): bool
    {
        return $this->checkExistence(fn () => $this->client->indices()->existsAlias($params));
    }

    public function getAlias(array $params): array
    {
        return $this->requireResponse($this->client->indices()->getAlias($params));
    }

    public function updateAliases(array $params): array
    {
        return $this->requireResponse($this->client->indices()->updateAliases($params));
    }

    private function checkExistence(callable $request): bool
    {
        try {
            $response = $request();
        } catch (Throwable $e) {
            if ($e->getCode() === 404) {
                return false;
            }
            throw $e;
        }

        if (is_bool($response)) {
            return $response;
        }
        // 8/9 的 HEAD 不抛 HTTP 异常。只读 asBool() 会将 403 和 5xx 误判为不存在。
        if (is_object($response) && method_exists($response, 'getStatusCode')) {
            $status = $response->getStatusCode();
            if ($status === 404) {
                return false;
            }
            $this->assertSuccessStatus($status);
            return true;
        }
        if (is_object($response) && method_exists($response, 'asBool')) {
            $exists = $response->asBool();
            if (is_bool($exists)) {
                return $exists;
            }
        }
        throw new UnexpectedValueException('Expected an Elasticsearch HEAD response.');
    }
}
