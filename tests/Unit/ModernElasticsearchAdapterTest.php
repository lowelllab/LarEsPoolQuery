<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModernElasticsearchAdapterTest extends TestCase
{
    public static function adapters(): array
    {
        return [
            '8.x' => [Elasticsearch8Adapter::class],
            '9.x' => [Elasticsearch9Adapter::class],
        ];
    }

    #[DataProvider('adapters')]
    public function test_official_response_objects_are_normalized_for_every_endpoint(string $adapter): void
    {
        $raw = new class {
            public function indices(): self
            {
                return $this;
            }

            public function __call(string $method, array $arguments): object
            {
                return new class($method, $arguments) {
                    public function __construct(private string $method, private array $arguments)
                    {
                    }

                    public function asArray(): array
                    {
                        if ($this->method === 'getMapping') {
                            return [$this->arguments[0]['index'] => ['mappings' => []]];
                        }
                        return [$this->method, $this->arguments];
                    }
                };
            }
        };

        $client = new $adapter($raw);
        $this->assertSame($raw, $client->raw());
        $this->assertSame(['info', []], $client->info());
        $this->assertSame(['products' => ['mappings' => []]], $client->getMapping(['index' => 'products']));
        foreach (['search', 'count', 'get', 'scroll', 'clearScroll'] as $method) {
            $params = ['key' => $method];
            $this->assertSame([$method, [$params]], $client->$method($params));
        }
    }

    #[DataProvider('adapters')]
    public function test_array_and_json_responses_remain_supported(string $adapter): void
    {
        $client = new $adapter(new class {
            public function info(): array
            {
                return ['cluster_name' => 'test'];
            }

            public function count(array $params): self
            {
                return $this;
            }

            public function asString(): string
            {
                return '{"count":3}';
            }
        });

        $this->assertSame(['cluster_name' => 'test'], $client->info());
        $this->assertSame(['count' => 3], $client->count([]));
    }
}
