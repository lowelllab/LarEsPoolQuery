<?php

namespace Lowell\EsQueryBuilder\Client;

use Elastic\Elasticsearch\Client as ModernClient;
use Elasticsearch\Client as LegacyClient;
use Lowell\EsQueryBuilder\Document\ByQueryException;
use Psr\Http\Message\ResponseInterface;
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
        try {
            $raw = $endpoint->$method($params);
            return $this->requireResponse($raw);
        } catch (Throwable $error) {
            if ($method === 'updateByQuery' || $method === 'deleteByQuery') {
                $counter = $method === 'updateByQuery' ? 'updated' : 'deleted';
                $this->throwIfByQueryResult($counter, $error, $raw ?? null);
            }
            throw $error;
        }
    }

    /** 按条件写入即使 HTTP 失败也可能已提交部分文档。只转换含执行进度的结果。 */
    private function throwIfByQueryResult(string $counter, Throwable $error, mixed $raw): void
    {
        $status = (int) $error->getCode();
        if ($status < 400 || $status > 599) {
            return;
        }
        try {
            // 8/9 默认从 SDK 异常取 PSR-7 响应，禁用异常时保留原始响应。7.17 直接以响应体作为异常消息。
            if ($raw === null && method_exists($error, 'getResponse')) {
                $raw = $error->getResponse();
            }
            $body = match (true) {
                $raw instanceof ResponseInterface => json_decode((string) $raw->getBody(), true, 512, JSON_THROW_ON_ERROR),
                is_object($raw) && method_exists($raw, 'asArray') => $raw->asArray(),
                $this instanceof Elasticsearch7Adapter => json_decode($error->getMessage(), true, 512, JSON_THROW_ON_ERROR),
                default => null,
            };
        } catch (Throwable) {
            // 读取响应失败时保留原异常，不能推断写入结果。
            return;
        }
        if (!is_array($body) || array_key_exists('error', $body)
            || !is_int($body[$counter] ?? null) || $body[$counter] < 0) {
            return;
        }
        $failures = $body['failures'] ?? null;
        if (($body['timed_out'] ?? false) === true
            || (is_array($failures) && array_is_list($failures) && is_array($failures[0] ?? null))) {
            throw new ByQueryException($body, $status, $error);
        }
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
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('bulk', $params), $params['body'] ?? null);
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

    public function getMapping(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->requireMappingResponse(
            $this->client->indices()->getMapping($params), $params,
        ));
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
