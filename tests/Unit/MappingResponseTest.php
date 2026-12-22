<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Client\Elasticsearch7Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class MappingResponseTest extends TestCase
{
    private function sdk(mixed $response): object
    {
        return new class($response) {
            public int $attempts = 0;

            public function __construct(public mixed $response) {}

            public function info(): array
            {
                return ['version' => ['number' => '8.19.0'], 'cluster_uuid' => 'test'];
            }

            public function indices(): self
            {
                return $this;
            }

            public function getMapping(array $params): mixed
            {
                ++$this->attempts;
                return $this->response;
            }
        };
    }

    #[TestWith([Elasticsearch8Adapter::class, 403])]
    #[TestWith([Elasticsearch9Adapter::class, 404])]
    #[TestWith([Elasticsearch8Adapter::class, 429])]
    #[TestWith([Elasticsearch9Adapter::class, 503])]
    public function test_http_error_is_checked_before_decoding_and_cannot_poison_a_retry(string $adapter, int $status): void
    {
        $raw = $this->sdk(new class($status) {
            public function __construct(private int $status) {}
            public function getStatusCode(): int { return $this->status; }
            public function asArray(): never { throw new \LogicException('Must not decode a rejected response.'); }
        });
        $client = new $adapter($raw);
        try {
            new QueryBuilder($client, 'catalog');
            $this->fail('An ignored SDK error must fail the mapping request.');
        } catch (RuntimeException $failure) {
            $this->assertSame($status, $failure->getCode());
        }
        $raw->response = ['catalog' => ['mappings' => ['properties' => ['sku' => ['type' => 'keyword']]]]];
        $this->assertStringContainsString('"term":{"sku":"X"}', (new QueryBuilder($client, 'catalog'))->where('sku', 'X')->toDslJson());
        $this->assertSame(2, $raw->attempts);
    }

    #[TestWith([Elasticsearch7Adapter::class])]
    #[TestWith([Elasticsearch8Adapter::class])]
    #[TestWith([Elasticsearch9Adapter::class])]
    public function test_distinguishes_an_error_body_from_legitimate_index_names(string $adapter): void
    {
        $raw = $this->sdk(['error' => ['type' => 'security_exception'], 'status' => 403]);
        $client = new $adapter($raw);
        try {
            $client->getMapping(['index' => 'catalog']);
            $this->fail('The error response was returned as a mapping.');
        } catch (RuntimeException $failure) {
            $this->assertSame(403, $failure->getCode());
        }
        $raw->response = ['error' => ['mappings' => []], 'status' => ['mappings' => ['dynamic' => false]]];
        $this->assertSame($raw->response, $client->getMapping(['index' => 'catalog']));
        $raw->response = [0 => ['mappings' => []]];
        $this->assertSame($raw->response, $client->getMapping(['index' => '0']));
        $raw->response = [];
        $this->assertSame([], $client->getMapping(['index' => 'logs-*']));
    }

    #[TestWith([[]])]
    #[TestWith([['error' => ['type' => 'bad_response']]])]
    #[TestWith([['catalog' => ['mappings' => []], 'broken' => null]])]
    #[TestWith([['catalog' => ['mappings' => 'invalid']]])]
    #[TestWith([['catalog' => ['mappings' => ['properties' => null]]]])]
    #[TestWith([['catalog' => ['mappings' => ['properties' => ['sku' => 'keyword']]]]])]
    public function test_rejects_malformed_mapping_responses_for_an_explicit_index(array $response): void
    {
        $client = new Elasticsearch8Adapter($this->sdk($response));
        $this->expectException(UnexpectedValueException::class);
        $client->getMapping(['index' => 'catalog']);
    }
}
