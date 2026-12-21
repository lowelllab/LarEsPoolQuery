<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use JsonException;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class QueryCacheIsolationTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_cache_uses_final_requests_including_subclass_filters_routing_and_count(bool $full): void
    {
        $client = new class extends FakeEsClient {
            public function search(array $params): array
            {
                parent::search($params);
                $region = $params['body']['query']['bool']['filter'][0]['term']['region'];
                $id = $params['routing'] . $region;
                return ['hits' => ['total' => ['value' => 1], 'hits' => [['_id' => $id]]]];
            }

            public function count(array $params): array
            {
                parent::count($params);
                return ['count' => (int) $params['routing']];
            }
        };
        $query = new class($client, 'items', ['skip_bootstrap' => true]) extends QueryBuilder {
            public int $built = 0;
            public int $region = 0;
            public string $routing = 'A';
            public string $countRouting = '1';

            protected function buildParams(bool $count = false): array
            {
                ++$this->built;
                $params = parent::buildParams($count);
                $params['routing'] = $count ? $this->countRouting : $this->routing;
                $params['body']['query']['bool']['filter'][] = ['term' => ['region' => $this->region]];
                return $params;
            }
        };
        $query->withCache()->cacheFullResult($full)->take(1);
        foreach ([[0, 'A'], [1, 'A'], [1, 'B'], [0, 'A']] as [$region, $routing]) {
            $query->region = $region;
            $query->routing = $routing;
            $this->assertSame($routing . $region, $query->get()->first()['_id']);
            $this->assertSame($routing . $region, $query->paginate(1, 1)->items()[0]['_id']);
        }
        $this->assertSame(12, $query->built, '每次 get 只构造一次请求，每次分页只构造一次 count 和 search');
        $this->assertCount(9, $client->calls, '第四轮应复用第一轮的缓存');
        $query->countRouting = '2';
        $this->assertSame(2, $query->paginate(1, 1)->total());
    }

    public function test_mapping_and_result_caches_are_isolated_by_client_cluster_and_tenant(): void
    {
        $first = new class extends FakeEsClient {
            public string $cluster = 'one';
            public string $type = 'keyword';

            public function info(): array
            {
                return parent::info() + ['cluster_uuid' => $this->cluster];
            }

            public function getMapping(array $params): array
            {
                parent::getMapping($params);
                return ['physical' => ['mappings' => ['properties' => ['tag' => ['type' => $this->type]]]]];
            }

            public function search(array $params): array
            {
                parent::search($params);
                return ['hits' => ['hits' => [['_id' => $this->type]]]];
            }
        };
        $other = clone $first;
        $read = static function ($client, string $scope) {
            $builder = new QueryBuilder($client, 'alias', ['cache_scope' => $scope]);
            $id = $builder->withCache()->get()->first()['_id'];
            $dsl = json_decode($builder->where('tag', 'blue')->toSql(), true);
            return [$id, array_key_first($dsl['query']['bool']['must'][0])];
        };

        $this->assertSame(['keyword', 'term'], $read($first, 'A'));
        $other->type = $first->type = 'text';
        $this->assertSame(['text', 'match'], $read($other, 'A'));
        $this->assertSame(['text', 'match'], $read($first, 'B'));
        $this->assertSame(['keyword', 'term'], $read($first, 'A'));
        $first->cluster = 'two';
        $this->assertSame(['text', 'match'], $read($first, 'A'));
        $first->cluster = 'one';
        QueryBuilder::clearMappingCache('physical');
        QueryBuilder::clearIndexCache('physical');
        $this->assertSame(['text', 'match'], $read($first, 'A'));
        $other->type = 'keyword';
        $this->assertSame(['keyword', 'term'], $read($other, 'A'));
    }

    public function test_factory_clients_share_only_with_matching_connection_and_credentials(): void
    {
        $key = static function (string $host, string $password): string {
            $client = EsClientFactory::fromConfig([
                'hosts' => [$host], 'username' => 'reader', 'password' => $password,
            ]);
            return (new class($client, 'products', ['skip_bootstrap' => true]) extends QueryBuilder {
                public function key(): string
                {
                    return $this->generateCacheKey();
                }
            })->key();
        };

        $one = $key('http://one:9200', 'first');
        $this->assertSame($one, $key('http://one:9200', 'first'));
        $this->assertNotSame($one, $key('http://two:9200', 'first'));
        $this->assertNotSame($one, $key('http://one:9200', 'second'));
    }

    public function test_clear_actual_index_invalidates_subclass_rewritten_target(): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'items', ['skip_bootstrap' => true]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                return ['index' => 'tenant_items'] + parent::buildParams($count);
            }
        };
        $query->withCache()->get();
        $query->get();
        $this->assertCount(1, $client->calls);
        QueryBuilder::clearIndexCache('tenant_items');
        $query->get();
        $this->assertCount(2, $client->calls);
    }

    public function test_default_search_window_stays_at_ten_when_reading_a_larger_full_result(): void
    {
        $client = new FakeEsClient([], ['hits' => [
            'total' => ['value' => 16],
            'hits' => array_map(fn ($id) => ['_id' => (string) $id], range(1, 16)),
        ]]);
        $query = new QueryBuilder($client, 'items', ['skip_bootstrap' => true, 'cache_enabled' => true]);
        $this->assertCount(16, (clone $query)->cacheFullResult()->take(20)->get());
        $this->assertCount(10, $query->get());
        $this->assertSame(['search'], array_column($client->calls, 'method'));
    }

    public function test_unencodable_request_cannot_reuse_a_shared_empty_key(): void
    {
        $query = new QueryBuilder($client = new FakeEsClient(), 'items', ['skip_bootstrap' => true]);
        $this->expectException(JsonException::class);
        try {
            $query->where('name', 'term', "\xB1")->withCache()->get();
        } finally {
            $this->assertSame([], $client->calls);
        }
    }
}
