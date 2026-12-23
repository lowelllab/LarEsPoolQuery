<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class ExecutionIsolationTest extends TestCase
{
    public function test_metrics_are_local_to_one_request_and_never_supply_document_or_distinct_totals(): void
    {
        $client = new FakeEsClient([], [
            'hits' => ['total' => 3, 'hits' => [['_id' => '1'], ['_id' => '2'], ['_id' => '3']]],
            'aggregations' => [
                'total' => ['value' => 2], 'max_id' => ['value' => 10], 'missing_group' => ['doc_count' => 0],
            ],
        ], 3);
        $query = new QueryBuilder($client, 'test_index', ['skip_bootstrap' => true]);
        $query->where('status', 1)->select('price')->skip(2)->take(4)->orderBy('id');
        $before = $query->toDslJson();
        $this->assertSame(2, $query->aggregate('value_count', 'optional', 'total')->first()['total']['value']);
        $this->assertSame(3, $query->count());
        $this->assertSame(3, $query->paginate(5, 1)->total());
        $this->assertSame($before, $query->toDslJson());
        $this->assertSame(['search', 'count', 'search'], array_column($client->calls, 'method'));
        $metric = $client->calls[0]['params'];
        $this->assertSame(0, $metric['size']);
        $this->assertArrayNotHasKey('from', $metric);
        $this->assertArrayNotHasKey('_source', $metric);
        $this->assertArrayNotHasKey('sort', $metric['body']);
        $this->assertArrayNotHasKey('aggs', $client->calls[2]['params']['body']);

        $query->aggregate('max', 'id', 'max_id');
        $this->assertSame(['max_id'], array_keys($client->calls[3]['params']['body']['aggs']));
        $this->assertSame(2, $query->distinct('status')->count());
        $this->assertSame($query->returnSearchAggrCount('status'), $client->calls[4]['params']['body']['aggs']);
    }

    public function test_count_honours_scoped_params_without_accepting_injected_metrics_or_hit_options(): void
    {
        $client = new FakeEsClient([], [
            'hits' => ['total' => ['value' => 9, 'relation' => 'eq']],
            'aggregations' => ['total' => ['value' => 5], 'missing_group' => ['doc_count' => 0]],
        ], 7);
        $query = new class($client, 'test_index', ['skip_bootstrap' => true]) extends QueryBuilder {
            public bool $postFilter = false;

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['routing'] = 'tenant';
                $params['body']['query']['bool']['filter'][] = ['term' => ['tenant' => 'A']];
                if ($this->postFilter) {
                    $params['body']['post_filter'] = ['term' => ['status' => 1]];
                }
                $params['body']['aggs']['total'] = ['max' => ['field' => 'price']];
                return $params;
            }
        };
        $query->addScriptField('tax', 'script')->orderBy('id')->take(1)->searchAfter([5]);
        $this->assertSame(7, $query->count());
        $params = $client->calls[0]['params'];
        $this->assertSame('count', $client->calls[0]['method']);
        $this->assertSame('tenant', $params['routing']);
        $this->assertSame(['query'], array_keys($params['body']));
        $this->assertSame([['term' => ['tenant' => 'A']]], $params['body']['query']['bool']['filter']);
        $query->postFilter = true;
        $this->assertSame(9, $query->count());
        $this->assertTrue($client->calls[1]['params']['body']['track_total_hits']);
        $this->assertSame(['term' => ['status' => 1]], $client->calls[1]['params']['body']['post_filter']);
        $this->assertSame(0, $client->calls[1]['params']['size']);
        $this->assertSame(5, $query->distinct('group')->count());
        $distinct = $client->calls[2]['params']['body'];
        $this->assertArrayNotHasKey('post_filter', $distinct);
        $this->assertSame([['term' => ['status' => 1]]], $distinct['query']['bool']['filter']);
        $this->assertSame($params['body']['query'], $distinct['query']['bool']['must'][0]);
        $this->assertSame($query->returnSearchAggrCount('group'), $distinct['aggs']);
    }

    public function test_failed_aggregate_and_temporary_columns_do_not_change_the_next_search(): void
    {
        $client = new class extends FakeEsClient {
            public function search(array $params): array
            {
                $result = parent::search($params);
                if (isset($params['body']['aggs'])) {
                    throw new RuntimeException('failure');
                }
                return $result;
            }
        };
        $query = new QueryBuilder($client, 'test_index', ['skip_bootstrap' => true]);
        $query->select('price as amount')->take(5)->orderBy('id')->searchAfter([3]);
        $before = $query->toDslJson();
        try {
            $query->aggregate('max', 'price', 'amount');
            $this->fail('The fake client should fail the metric.');
        } catch (RuntimeException $e) {
            $this->assertSame('failure', $e->getPrevious()?->getMessage());
        }
        $this->assertSame($before, $query->toDslJson());
        $this->assertArrayNotHasKey('search_after', $client->calls[0]['params']['body']);
        $query->first(['id as other']);
        $query->get(['status']);
        $query->get();
        $this->assertSame([0, 1, 5, 5], array_column(array_column($client->calls, 'params'), 'size'));
        $this->assertSame(['price'], $client->calls[3]['params']['body']['_source']);
        $this->assertSame([3], $client->calls[3]['params']['body']['search_after']);
    }

    public function test_script_fields_retain_arrays_without_overwriting_projection_or_leaking_other_fields(): void
    {
        $client = new FakeEsClient([], ['hits' => ['hits' => [[
            '_id' => '7', '_source' => ['name' => 'desk'],
            'fields' => ['label' => ['one', 'two'], 'private' => ['hidden']],
        ]]]]);
        $query = new QueryBuilder($client, 'test_index', ['skip_bootstrap' => true]);
        $row = $query->select('name as label')->addScriptField('label', 'script')->first();
        $this->assertSame('desk', $row['label']);
        $this->assertSame(['label' => ['one', 'two']], $row['_fields']);
        $this->expectException(UnexpectedValueException::class);
        $query->first(['name as _fields']);
    }

    public function test_missing_value_count_never_becomes_a_successful_zero(): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'test_index', [
            'skip_bootstrap' => true, 'throw_exceptions' => false,
        ]);
        $this->expectException(UnexpectedValueException::class);
        $query->count('price');
    }

    public function test_a_post_filter_that_cannot_be_applied_is_not_silently_ignored(): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'test_index', ['skip_bootstrap' => true]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['q'] = 'sku:abc';
                $params['body']['post_filter'] = ['term' => ['tenant' => 'a']];
                return $params;
            }
        };
        $this->expectException(\InvalidArgumentException::class);
        try {
            $query->aggregate('max', 'price', 'max_price');
        } finally {
            $this->assertSame([], $client->calls);
        }
    }
}
