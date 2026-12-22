<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\ByQueryException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

final class WriteAdapterTest extends TestCase
{
    private function raw(mixed $response): object
    {
        return new class($response) {
            public array $calls = [];
            private string $namespace = '';

            public function __construct(public mixed $response)
            {
            }

            public function indices(): self
            {
                $this->namespace = 'indices.';
                return $this;
            }

            public function __call(string $method, array $arguments): mixed
            {
                $this->calls[] = [$this->namespace . $method, $arguments];
                $this->namespace = '';
                if ($this->response instanceof Throwable) {
                    throw $this->response;
                }
                return $this->response;
            }
        };
    }

    private function response(int $status, array $body = []): object
    {
        return new class($status, $body) {
            public function __construct(private int $status, private array $body)
            {
            }

            public function getStatusCode(): int
            {
                return $this->status;
            }

            public function asBool(): bool
            {
                return $this->status >= 200 && $this->status < 300;
            }

            public function asArray(): array
            {
                return $this->body;
            }
        };
    }

    #[TestWith([Elasticsearch7Adapter::class])]
    #[TestWith([Elasticsearch8Adapter::class])]
    #[TestWith([Elasticsearch9Adapter::class])]
    public function test_routes_endpoints_and_preserves_parameters_and_responses(string $adapter): void
    {
        $legacy = $adapter === Elasticsearch7Adapter::class;
        $result = ['acknowledged' => true];
        $raw = $this->raw($legacy ? $result : $this->response(200, $result));
        $client = new $adapter($raw);
        $this->assertInstanceOf(DocumentClientInterface::class, $client);
        $this->assertInstanceOf(IndexClientInterface::class, $client);

        $params = ['index' => 'products', 'id' => '0', 'refresh' => true, 'body' => ['title' => '中文']];
        foreach (['index', 'create', 'get', 'update', 'delete', 'updateByQuery', 'deleteByQuery'] as $method) {
            $this->assertSame($result, $client->$method($params));
            $this->assertSame([$method, [$params]], array_pop($raw->calls));
        }

        $params = ['index' => 'products'];
        foreach ([
            'createIndex' => 'create', 'deleteIndex' => 'delete', 'getIndex' => 'get',
            'refreshIndex' => 'refresh', 'getMapping' => 'getMapping', 'putMapping' => 'putMapping',
            'getSettings' => 'getSettings', 'putSettings' => 'putSettings',
            'getAlias' => 'getAlias', 'updateAliases' => 'updateAliases',
        ] as $method => $endpoint) {
            $expected = $method === 'getMapping' ? ['products' => ['mappings' => []]] : $result;
            $raw->response = $legacy ? $expected : $this->response(200, $expected);
            $this->assertSame($expected, $client->$method($params));
            $this->assertSame(['indices.' . $endpoint, [$params]], array_pop($raw->calls));
        }

        $params = ['body' => [['delete' => ['_index' => 'products', '_id' => '0']]]];
        $partial = ['errors' => true, 'items' => [['delete' => ['status' => 404]]]];
        $raw->response = $legacy ? $partial : $this->response(200, $partial);
        $this->assertSame($partial, $client->bulk($params));
        $this->assertSame(['bulk', [$params]], array_pop($raw->calls));

        foreach (['exists' => 'exists', 'indexExists' => 'indices.exists', 'aliasExists' => 'indices.existsAlias'] as $method => $endpoint) {
            $params = ['index' => 'products'];
            $raw->response = $legacy ? true : $this->response(200);
            $this->assertTrue($client->$method($params));
            $this->assertSame([$endpoint, [$params]], array_pop($raw->calls));
            $raw->response = $legacy ? false : $this->response(404);
            $this->assertFalse($client->$method($params));
        }
    }

    public function test_head_supports_boolean_only_response_and_thrown_404(): void
    {
        $raw = $this->raw(new class {
            public function asBool(): bool
            {
                return false;
            }
        });
        $client = new Elasticsearch8Adapter($raw);
        $this->assertFalse($client->exists([]));
        $raw->response = new RuntimeException('missing', 404);
        $this->assertFalse($client->indexExists([]));
    }

    public function test_an_ignored_error_body_is_not_a_successful_write(): void
    {
        $client = new Elasticsearch7Adapter($this->raw(['status' => 409, 'error' => ['type' => 'version_conflict_engine_exception']]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(409);
        $client->create([]);
    }

    #[TestWith([Elasticsearch7Adapter::class, 'updateByQuery', 'updated'])]
    #[TestWith([Elasticsearch8Adapter::class, 'deleteByQuery', 'deleted'])]
    #[TestWith([Elasticsearch9Adapter::class, 'updateByQuery', 'updated'])]
    public function test_by_query_http_failures_keep_the_progress_and_original_error(
        string $adapter,
        string $operation,
        string $counter,
    ): void {
        $result = [$counter => 2, 'timed_out' => false, 'failures' => [['status' => 409, 'id' => 'sensitive']]];
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        $error = $adapter === Elasticsearch7Adapter::class
            ? new RuntimeException($json, 409)
            : new class($json) extends RuntimeException {
                public function __construct(private string $json)
                {
                    parent::__construct('Conflict', 409);
                }

                public function getResponse(): Response
                {
                    return new Response(409, [], $this->json);
                }
            };
        $raw = $this->raw($error);
        $client = new $adapter($raw);
        try {
            $client->$operation(['index' => 'products']);
            $this->fail('Partial write must throw.');
        } catch (ByQueryException $e) {
            $this->assertSame($result, $e->response);
            $this->assertSame(409, $e->getCode());
            $this->assertSame($error, $e->getPrevious());
            $this->assertStringNotContainsString('sensitive', $e->getMessage());
            $this->assertCount(1, $raw->calls);
        }
    }

    public function test_by_query_timeout_preserves_results_when_sdk_http_exceptions_are_disabled(): void
    {
        $result = ['deleted' => 4, 'timed_out' => true, 'failures' => []];
        $client = new Elasticsearch9Adapter($this->raw($this->response(408, $result)));
        try {
            $client->deleteByQuery([]);
            $this->fail('A timed-out delete must throw.');
        } catch (ByQueryException $e) {
            $this->assertSame($result, $e->response);
            $this->assertSame(408, $e->getCode());
        }
    }

    #[TestWith(['{"error":{"type":"bad_request"},"status":400}', 400])]
    #[TestWith(['{"updated":1,"failures":[{"status":400}]}', 400])]
    #[TestWith(['{"deleted":1,"failures":[],"timed_out":false}', 500])]
    #[TestWith(['{"deleted":1,"failures":[{"status":409}]}', 0])]
    #[TestWith(['not JSON', 503])]
    public function test_unknown_by_query_failures_propagate_unchanged(string $message, int $status): void
    {
        $error = new RuntimeException($message, $status);
        $client = new Elasticsearch7Adapter($this->raw($error));
        try {
            $client->deleteByQuery([]);
            $this->fail('Unknown write outcome must throw.');
        } catch (Throwable $e) {
            $this->assertSame($error, $e);
        }
    }

    public function test_unreadable_response_cannot_replace_the_original_exception(): void
    {
        $error = new class('Bad gateway', 502) extends RuntimeException {
            public function getResponse(): never
            {
                throw new RuntimeException('Body unavailable.');
            }
        };
        $client = new Elasticsearch8Adapter($this->raw($error));
        try {
            $client->updateByQuery([]);
            $this->fail('A failed update must throw.');
        } catch (Throwable $e) {
            $this->assertSame($error, $e);
        }
    }

    #[TestWith(['exists', 401])]
    #[TestWith(['indexExists', 403])]
    #[TestWith(['aliasExists', 503])]
    #[TestWith(['delete', 404])]
    #[TestWith(['getAlias', 403])]
    public function test_http_errors_are_not_reported_as_absence_or_success(string $method, int $status): void
    {
        $client = new Elasticsearch9Adapter($this->raw($this->response($status, ['error' => 'failure'])));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode($status);
        $client->$method([]);
    }

    #[TestWith(['delete', 404])]
    #[TestWith(['getAlias', 404])]
    #[TestWith(['aliasExists', 403])]
    #[TestWith(['update', 409])]
    public function test_client_exceptions_propagate_unchanged(string $method, int $status): void
    {
        $error = new RuntimeException('failure', $status);
        $client = new Elasticsearch7Adapter($this->raw($error));
        try {
            $client->$method([]);
            $this->fail('The adapter swallowed an SDK error.');
        } catch (RuntimeException $actual) {
            $this->assertSame($error, $actual);
        }
    }

    #[TestWith(['bulk', null])]
    #[TestWith(['index', []])]
    #[TestWith(['updateAliases', false])]
    #[TestWith(['exists', []])]
    public function test_invalid_responses_are_not_treated_as_success(string $method, mixed $response): void
    {
        $client = new Elasticsearch8Adapter($this->raw($response));
        $this->expectException(UnexpectedValueException::class);
        $client->$method([]);
    }
}
