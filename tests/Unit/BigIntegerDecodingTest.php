<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Elastic\Elasticsearch\ClientBuilder as ModernBuilder;
use Elastic\Transport\Exception\InvalidJsonException;
use Elasticsearch\ClientBuilder as LegacyBuilder;
use Elasticsearch\Common\Exceptions\Serializer\JsonErrorException;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Ring\Future\CompletedFutureArray;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Serializer;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

final class BigIntegerDecodingTest extends TestCase
{
    /** 仅替换 HTTP 层，让实际安装的 SDK 处理原始 JSON 数字。 */
    private function wrapped(string $body, string $type = 'application/json'): EsClientInterface
    {
        if (class_exists(LegacyBuilder::class)) {
            $builder = LegacyBuilder::create()->setSerializer(new Elasticsearch7Serializer())
                ->setHandler(static fn () => new CompletedFutureArray([
                    'status' => 200, 'headers' => [], 'effective_url' => 'http://es.invalid:9200',
                    'transfer_stats' => ['total_time' => 0, 'content_type' => $type],
                    'body' => Utils::streamFor($body)->detach(),
                ]));
        } else {
            $http = $this->createStub(ClientInterface::class);
            $http->method('sendRequest')->willReturnCallback(static fn () => new Response(
                200, ['Content-Type' => $type, 'X-Elastic-Product' => 'Elasticsearch'], $body
            ));
            $builder = ModernBuilder::create()->setHttpClient($http);
        }
        return EsClientFactory::wrap($builder->setHosts(['http://es.invalid:9200'])->build());
    }

    #[TestWith(['application/json; charset=UTF-8'])]
    #[TestWith(['application/vnd.elasticsearch+json;compatible-with=8'])]
    public function test_search_pit_and_scroll_preserve_distinct_sort_values(string $type): void
    {
        $client = $this->wrapped('{"hits":{"hits":[
            {"_id":"a","sort":[18446744073709551614,1,0.25,null],"_source":{"rank":18446744073709551614}},
            {"_id":"b","sort":[18446744073709551615,2,0.75,null],"_source":{"rank":18446744073709551615}}
        ]}}', $type);
        foreach ([
            $client->search(['index' => 'products']),
            $client->search(['body' => ['pit' => ['id' => 'test']]]),
            $client->search(['index' => 'products', 'scroll' => '1m']),
            $client->scroll(['scroll_id' => 'test']),
        ] as $response) {
            [$a, $b] = $response['hits']['hits'];
            $this->assertSame(['18446744073709551614', 1, 0.25, null], $a['sort']);
            $this->assertSame(['18446744073709551615', 2, 0.75, null], $b['sort']);
            $this->assertSame($b['_source']['rank'], $b['sort'][0]);
        }
    }

    public function test_get_retains_native_integer_types_until_php_overflows(): void
    {
        $client = $this->wrapped('{"_source":{"rank":18446744073709551615,"limit":' . PHP_INT_MAX . '}}');
        $this->assertSame(['rank' => '18446744073709551615', 'limit' => PHP_INT_MAX],
            $client->get(['index' => 'products', 'id' => 'b'])['_source']);
    }

    public function test_invalid_json_keeps_the_installed_sdk_exception(): void
    {
        $this->expectException(class_exists(LegacyBuilder::class) ? JsonErrorException::class : InvalidJsonException::class);
        $this->wrapped('{"hits":')->search(['index' => 'products']);
    }

    public function test_non_json_responses_still_use_the_sdk_decoder(): void
    {
        $adapter = new Elasticsearch8Adapter(new class {
            public function sql(): self { return $this; }
            public function query(array $params): self { return $this; }
            public function getHeaderLine(string $name): string { return 'text/csv'; }
            public function asString(): never { throw new \LogicException('Unexpected JSON conversion.'); }
            public function asArray(): array { return [['a', 'b']]; }
        });
        $this->assertSame([['a', 'b']], $adapter->sqlQuery(['format' => 'csv']));
    }
}
