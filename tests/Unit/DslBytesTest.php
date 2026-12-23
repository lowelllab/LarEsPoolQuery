<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Elastic\Elasticsearch\ClientBuilder as ModernBuilder;
use Elasticsearch\ClientBuilder as LegacyBuilder;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Ring\Future\CompletedFutureArray;
use InvalidArgumentException;
use JsonSerializable;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Serializer;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Query\Optimization\QueryComplexityAnalyzer;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

final class DslBytesTest extends TestCase
{
    private array $sent = [];

    /** 只替换 HTTP 发送，核对 SDK 最终生成的未压缩正文。 */
    private function wireClient(): EsClientInterface
    {
        $response = '{"hits":{"hits":[]}}';
        if (class_exists(LegacyBuilder::class)) {
            $builder = LegacyBuilder::create()->setSerializer(new Elasticsearch7Serializer())
                ->setHandler(function (array $request) use ($response) {
                    $this->sent[] = $request['body'];
                    return new CompletedFutureArray([
                        'status' => 200, 'headers' => [], 'effective_url' => 'http://es.invalid:9200',
                        'transfer_stats' => ['total_time' => 0, 'content_type' => 'application/json'],
                        'body' => Utils::streamFor($response)->detach(),
                    ]);
                });
        } else {
            $http = $this->createStub(ClientInterface::class);
            $http->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use ($response) {
                $this->sent[] = (string) $request->getBody();
                $headers = ['Content-Type' => 'application/json', 'X-Elastic-Product' => 'Elasticsearch'];
                return new Response(200, $headers, $response);
            });
            $builder = ModernBuilder::create()->setHttpClient($http);
        }
        return EsClientFactory::wrap($builder->setHosts(['http://es.invalid:9200'])->build());
    }

    public function test_vector_coordinates_signed_zero_and_unicode_match_the_compact_body(): void
    {
        $client = $this->wireClient();
        $coordinates = [0.0, -0.0, 1.0, -2.0, 0.125, 1];
        $query = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true]))
            ->whereDisMax([['knn' => [
                'field' => 'embedding', 'query_vector' => $coordinates, 'k' => 1, 'num_candidates' => 8,
                'filter' => ['terms' => ['name' => ['蓝色/β', '😀']]],
            ]]]);
        $compact = $query->toDslJson();
        $original = $query->toDslJson(optimized: false);
        $stats = $query->queryStats();
        $this->assertSame([], $this->sent);
        $this->assertSame(2, $stats['terms_values']);
        $this->assertSame(strlen($compact), $stats['optimized_bytes']);
        $this->assertSame(strlen($original), $stats['dsl_bytes']);
        foreach ([$compact, $original] as $json) {
            $this->assertStringContainsString('[0.0,-0.0,1.0,-2.0,0.125,1]', $json);
            $this->assertStringContainsString('\u84dd\u8272\/\u03b2', $json);
        }
        $query->get();
        $this->assertSame([$compact], $this->sent);
        $body = json_decode($compact, false, flags: JSON_THROW_ON_ERROR);
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT;
        $this->assertSame(json_encode($body, $flags), $query->toSql());
    }

    public function test_sign_of_zero_can_change_the_budget_even_when_php_considers_the_bodies_identical(): void
    {
        $first = ['query' => ['term' => ['price' => 0.0]]];
        $second = ['query' => ['term' => ['price' => -0.0]]];
        $size = strlen('{"query":{"term":{"price":0.0}}}');
        $stats = QueryComplexityAnalyzer::analyze($first, $second, ['max_dsl_bytes' => $size]);
        $this->assertSame($size, $stats['dsl_bytes']);
        $this->assertSame($size + 1, $stats['optimized_bytes']);
        $this->assertCount(1, $stats['warnings']);
    }

    public function test_byte_limit_is_checked_before_reading_a_warm_page_and_includes_pagination_options(): void
    {
        $client = new FakeEsClient();
        $build = static fn (?int $limit) => (new QueryBuilder($client, 'items', [
            'skip_bootstrap' => true, 'throw_exceptions' => false,
            'optimization' => ['complexity' => ['max_dsl_bytes' => $limit, 'mode' => 'throw']],
        ]))->whereIn('price', [1.0, 2.0])->withCache();
        $build(null)->paginate(2, 1);
        $body = $client->calls[0]['params']['body'];
        $this->assertTrue($body['track_total_hits']);
        $bytes = strlen(json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $build($bytes)->paginate(2, 1);
        $query = $build($bytes - 1);
        $this->assertSame([], $query->queryStats()['warnings']);
        try {
            $query->paginate(2, 1);
            $this->fail('Expected the final search body to exceed the byte limit.');
        } catch (InvalidArgumentException $error) {
            $warning = sprintf('max_dsl_bytes exceeded (%d > %d)', $bytes, $bytes - 1);
            $this->assertStringContainsString($warning, $error->getMessage());
        }
        $this->assertSame(['search'], array_column($client->calls, 'method'));
    }

    public function test_a_custom_client_pays_no_encoding_cost_by_default_and_limits_measure_the_final_body_once(): void
    {
        $option = new class implements JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): float
            {
                ++$this->calls;
                return 1.0;
            }
        };
        $client = new FakeEsClient();
        foreach ([null, 1024] as $limit) {
            $query = new class($client, 'items', [
                'skip_bootstrap' => true, 'optimization' => ['complexity' => ['max_dsl_bytes' => $limit]],
            ]) extends QueryBuilder {
                public JsonSerializable $option;

                protected function buildParams(bool $count = false): array
                {
                    $params = parent::buildParams($count);
                    $params['body']['min_score'] = $this->option;
                    return $params;
                }
            };
            $query->option = $option;
            $query->withCache(false)->get();
            $this->assertSame($limit === null ? 0 : 1, $option->calls);
        }
        $this->assertSame($option, $client->calls[1]['params']['body']['min_score']);
    }
}
