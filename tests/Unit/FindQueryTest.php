<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elasticsearch\Common\Exceptions\Missing404Exception;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use RuntimeException;
use UnexpectedValueException;

class FindQueryTest extends TestCase
{
    public function test_find_includes_scope_and_aliases_without_mutating_the_builder(): void
    {
        $client = new FakeEsClient([], ['hits' => ['hits' => [
            ['_id' => '7', '_source' => ['name' => 'desk']],
        ]]]);
        $query = (new QueryBuilder($client, 'test_index'))
            ->where('status', 'term', 1, 'filter')
            ->select('name as title')->orderBy('id')->skip(4)->take(2);
        $original = json_decode($query->toSql(), true);
        $client->calls = [];

        $this->assertSame(['title' => 'desk', '_id' => '7'], $query->find(7)->all());
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $params = $client->calls[0]['params'];
        $this->assertSame(['name'], $params['body']['_source']);
        $this->assertSame(1, $params['size']);
        $this->assertSame([$original['query']], $params['body']['query']['bool']['must']);
        $this->assertSame([['ids' => ['values' => ['7']]]], $params['body']['query']['bool']['filter']);

        $query->find(7, 'name', 'status');
        $this->assertSame(['name', 'status'], $client->calls[1]['params']['body']['_source']);
        $query->get();
        $this->assertSame($original, $client->calls[2]['params']['body']);
        $this->assertSame(4, $client->calls[2]['params']['from']);
        $this->assertSame(2, $client->calls[2]['params']['size']);
        $this->assertSame(['name'], $client->calls[2]['params']['body']['_source']);
    }

    public function test_find_preserves_subclass_scope_even_without_explicit_where(): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'test_index') extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['query']['bool']['filter'][] = ['term' => ['tenant' => 'a']];
                return $params + ['routing' => 'a'];
            }
        };
        $client->calls = [];

        $this->assertNull($query->find('7'));
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $params = $client->calls[0]['params'];
        $this->assertSame('a', $params['routing']);
        $this->assertSame([['term' => ['tenant' => 'a']]], $params['body']['query']['bool']['must'][0]['bool']['filter']);
    }

    public function test_find_uses_search_for_aliases_and_unresolved_targets(): void
    {
        $client = new FakeEsClient();
        $alias = new QueryBuilder($client, 'tenant_alias');
        $unknown = new QueryBuilder($client, 'test_index', ['skip_bootstrap' => true]);
        $client->calls = [];

        $this->assertNull($alias->find(7));
        $this->assertNull($unknown->find(7));
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));
        $this->assertSame('tenant_alias', $client->calls[0]['params']['index']);
    }

    public function test_find_keeps_should_only_groups_independent_of_the_id_filter(): void
    {
        $client = new FakeEsClient();
        $query = new QueryBuilder($client, 'test_index', ['force_minimum_should_match' => false]);
        $client->calls = [];
        $query->orWhere('status', 'term', 1)->find(7);
        $inner = $client->calls[0]['params']['body']['query']['bool']['must'][0]['bool'];
        $this->assertSame([['term' => ['status' => 1]]], $inner['should']);
        $this->assertArrayNotHasKey('filter', $inner);
    }

    public function test_find_checks_the_current_mapping_after_invalidation_of_a_physical_index(): void
    {
        $client = new class extends FakeEsClient {
            public bool $migrated = false;

            public function getMapping(array $params): array
            {
                $mapping = parent::getMapping($params);
                return $this->migrated ? ['physical_v2' => $mapping['test_index']] : $mapping;
            }
        };
        $query = new QueryBuilder($client, 'test_index');
        $client->migrated = true;
        QueryBuilder::clearMappingCache('test_index');
        $client->calls = [];

        $this->assertNull($query->find('7'));
        $this->assertSame(['getMapping', 'search'], array_column($client->calls, 'method'));
        $this->assertSame('test_index', $client->calls[1]['params']['index']);

        $client->calls = [];
        $query->withCache()->get();
        $query->get();
        QueryBuilder::clearIndexCache('physical_v2');
        $query->get();
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));
    }

    public function test_find_discards_unverified_get_hits_and_searches_with_the_original_projection(): void
    {
        foreach (['physical_v2', null] as $actual) {
            $client = new class extends FakeEsClient {
                public ?string $actual;

                public function get(array $params): array
                {
                    parent::get($params);
                    return array_filter(['_index' => $this->actual, '_id' => '7', '_source' => ['name' => 'hidden']]);
                }
            };
            $client->actual = $actual;
            $query = new QueryBuilder($client, 'test_index');
            $client->calls = [];

            $this->assertNull($query->select('name as label')->find('7'));
            $this->assertSame(['get', 'search'], array_column($client->calls, 'method'));
            $params = $client->calls[1]['params'];
            $this->assertSame('test_index', $params['index']);
            $this->assertSame(['name'], $params['body']['_source']);
            $this->assertSame([['ids' => ['values' => ['7']]]], $params['body']['query']['bool']['filter']);
        }
    }

    public function test_find_keeps_literal_boolean_fields_on_get_but_uses_id_search_for_commas(): void
    {
        $client = new class extends FakeEsClient {
            public function get(array $params): array
            {
                return parent::get($params) + ['_index' => $params['index']];
            }
        };
        $query = new QueryBuilder($client, 'test_index');
        $client->calls = [];
        foreach (['true', 'false'] as $i => $field) {
            $query->select($field)->find(1);
            $this->assertSame('get', $client->calls[$i]['method']);
            $this->assertSame([$field], $client->calls[$i]['params']['_source_includes']);
            $this->assertArrayNotHasKey('_source', $client->calls[$i]['params']);
        }
        $query->select('name,price')->find(1);
        $this->assertSame('search', $client->calls[2]['method']);
        $this->assertSame(['name,price'], $client->calls[2]['params']['body']['_source']);
        $this->assertSame([['ids' => ['values' => ['1']]]], $client->calls[2]['params']['body']['query']['bool']['filter']);
    }

    public function test_find_direct_get_preserves_projection_and_field_aliases(): void
    {
        $client = new class extends FakeEsClient {
            public function get(array $params): array
            {
                parent::get($params);
                return ['_index' => 'test_index', '_id' => '0', 'found' => true, '_source' => ['name' => 'desk']];
            }
        };
        $query = new QueryBuilder($client, 'test_index');
        $client->calls = [];
        $this->assertSame(['title' => 'desk', '_id' => '0'], $query->select('name as title')->find(0)->all());
        $this->assertSame('get', $client->calls[0]['method']);
        $this->assertSame(['name'], $client->calls[0]['params']['_source_includes']);
    }

    public function test_find_applies_result_policy_to_get_and_search_without_injecting_sort_metadata(): void
    {
        $client = new class extends FakeEsClient {
            private const HIT = [
                '_index' => 'test_index', '_id' => '7',
                '_source' => ['name' => 'desk', 'cost' => 100, 'sort' => 'business', '_sort' => 5],
            ];

            public function get(array $params): array
            {
                parent::get($params);
                return self::HIT;
            }

            public function search(array $params): array
            {
                parent::search($params);
                return ['hits' => ['hits' => [self::HIT + ['sort' => [7]]]]];
            }
        };
        $query = new class($client, 'test_index') extends QueryBuilder {
            public bool $visible = true;

            protected function processResults(array $response)
            {
                return parent::processResults($response)
                    ->filter(fn () => $this->visible)
                    ->map(fn ($row) => array_diff_key($row, ['cost' => true]));
            }
        };
        $query->select('name as label', 'sort', '_sort', 'cost');
        $expected = ['label' => 'desk', 'sort' => 'business', '_sort' => 5, '_id' => '7'];
        $this->assertSame($expected, $query->find(7)->all());
        $this->assertSame($expected, $query->where('status', 1)->find(7)->all());
        $this->assertSame([7], $query->get()->first()['_sort']);
        $query->visible = false;
        $this->assertNull($query->find(7));
    }

    public function test_find_distinguishes_missing_document_from_missing_index_on_each_sdk(): void
    {
        $client = new class extends FakeEsClient {
            public function get(array $params): array
            {
                $body = match ($params['id']) {
                    'missing' => '{"_id":"missing","found":false}',
                    'index' => '{"error":{"type":"index_not_found_exception"},"status":404}',
                    default => null,
                };
                if ($body === null) {
                    return ['_id' => $params['id'], 'found' => false];
                }
                if (class_exists(Missing404Exception::class)) {
                    throw new Missing404Exception($body, 404);
                }
                throw (new ClientResponseException('Not Found', 404))->setResponse(new Response(404, [], $body));
            }
        };
        $query = new QueryBuilder($client, 'test_index');
        $this->assertNull($query->find('unavailable'));
        $this->assertNull($query->find('missing'));
        $this->expectException(class_exists(Missing404Exception::class) ? Missing404Exception::class : ClientResponseException::class);
        $query->find('index');
    }

    public function test_find_does_not_convert_network_failures_to_null(): void
    {
        $client = new class extends FakeEsClient {
            public function get(array $params): array
            {
                throw new RuntimeException('connection lost');
            }
        };
        $this->expectException(RuntimeException::class);
        (new QueryBuilder($client, 'test_index'))->find('7');
    }

    public function test_find_rejects_incomplete_search_results(): void
    {
        $client = new FakeEsClient([], ['timed_out' => true, 'hits' => ['hits' => []]]);
        $this->expectException(UnexpectedValueException::class);
        (new QueryBuilder($client, 'test_index'))->where('status', 1)->find('7');
    }

    public function test_find_does_not_allow_q_to_override_scoped_dsl(): void
    {
        $query = new class(new FakeEsClient(), 'test_index') extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                return parent::buildParams($count) + ['q' => 'status:1'];
            }
        };
        $this->expectException(InvalidArgumentException::class);
        $query->where('status', 0)->find('7');
    }
}
