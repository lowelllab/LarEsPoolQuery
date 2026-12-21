<?php

namespace Lowell\EsQueryBuilder\Client;

use Elastic\Elasticsearch\Client as ModernClient;
use Elasticsearch\Client as LegacyClient;
use Throwable;
use UnexpectedValueException;

/**
 * 7.17、8 和 9 使用相同的端点名，文档和索引的同名端点按命名空间区分。
 * @internal
 */
trait SupportsWriteOperations
{
    /**
     * 响应丢失时服务端可能已提交写入或创建、推进 Scroll / PIT / SQL 游标。禁止自动重放，保留普通读取的故障切换能力。
     * 8/9 的重试次数属于 Transport，不能临时修改共享实例（常驻进程中可能并发读取）。
     */
    private function sendOnce(string $method, array $params, ?string $namespace = null): array
    {
        $client = $this->client;
        if ($client instanceof LegacyClient) {
            $params['client']['never_retry'] = true;
        } elseif ($client instanceof ModernClient) {
            $transport = clone $client->getTransport();
            $transport->setRetries(0);
            $client = new ModernClient($transport, $client->getLogger());
            $client->setResponseException($this->client->getResponseException());
            $client->setElasticMetaHeader($this->client->getElasticMetaHeader());
            if (method_exists($client, 'setServerless')) {
                $client->setServerless($this->client->getServerless());
            }
        }

        $endpoint = $namespace === null ? $client : $client->{$namespace}();
        return $this->requireResponse($endpoint->$method($params));
    }

    public function index(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('index', $params));
    }

    public function create(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('create', $params));
    }

    public function exists(array $params): bool
    {
        return $this->execute(__FUNCTION__, fn () => $this->checkExistence(fn () => $this->client->exists($params)));
    }

    public function update(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('update', $params));
    }

    public function delete(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('delete', $params));
    }

    public function updateByQuery(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('updateByQuery', $params));
    }

    public function deleteByQuery(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('deleteByQuery', $params));
    }

    public function bulk(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('bulk', $params));
    }

    public function indexExists(array $params): bool
    {
        return $this->execute(__FUNCTION__, fn () => $this->checkExistence(fn () => $this->client->indices()->exists($params)));
    }

    public function createIndex(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('create', $params, 'indices'));
    }

    public function getIndex(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->requireResponse($this->client->indices()->get($params)));
    }

    public function deleteIndex(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('delete', $params, 'indices'));
    }

    public function refreshIndex(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('refresh', $params, 'indices'));
    }

    public function putMapping(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('putMapping', $params, 'indices'));
    }

    public function getSettings(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->requireResponse($this->client->indices()->getSettings($params)));
    }

    public function putSettings(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('putSettings', $params, 'indices'));
    }

    public function aliasExists(array $params): bool
    {
        return $this->execute(__FUNCTION__, fn () => $this->checkExistence(fn () => $this->client->indices()->existsAlias($params)));
    }

    public function getAlias(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->requireResponse($this->client->indices()->getAlias($params)));
    }

    public function updateAliases(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('updateAliases', $params, 'indices'));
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
