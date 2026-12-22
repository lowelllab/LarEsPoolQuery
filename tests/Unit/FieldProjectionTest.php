<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Fiber;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use UnexpectedValueException;

final class FieldProjectionTest extends TestCase
{
    private function esQuery(array $source, ?FakeEsClient &$client = null): QueryBuilder
    {
        $client = new FakeEsClient([], ['hits' => ['hits' => [['_id' => '1', '_source' => $source]]]]);
        return new QueryBuilder($client, 'test_index', ['skip_bootstrap' => true]);
    }

    public function test_only_source_paths_are_sent_and_siblings_are_preserved(): void
    {
        $query = $this->esQuery([
            'profile' => ['address' => ['city' => 'Xi’an'], 'age' => 0, 'name' => null],
            'category' => 'book',
        ], $client);
        $row = $query->select(['profile.name AS person', 'profile.age'], 'profile.address.city town',
            'category as sort', 'profile.missing as absent')->first();
        $this->assertSame(['profile.name', 'profile.age', 'profile.address.city', 'category', 'profile.missing'],
            $client->calls[0]['params']['_source']);
        $this->assertArrayHasKey('person', $row);
        $this->assertNull($row['person']);
        $this->assertArrayNotHasKey('absent', $row);
        $this->assertSame(['age' => 0], $row['profile']);
        $this->assertSame('Xi’an', $row['town']);
        $this->assertSame('book', $row['sort']);
    }

    public function test_flat_dots_and_returned_object_arrays_support_aliases(): void
    {
        $query = $this->esQuery([
            'profile.name' => 'Ada', 'items' => [['sku' => 'A', 'active' => false], ['sku' => null, 'active' => true]],
        ]);
        $row = $query->find(1, ['profile.name as person', 'items.sku as codes', 'items.active as flags']);
        $this->assertSame(['person' => 'Ada', 'codes' => ['A', null], 'flags' => [false, true], '_id' => '1'],
            $row->all());
    }

    #[TestWith([[]])]
    #[TestWith([[[], [[]]]])]
    #[TestWith([['category as _id']])]
    #[TestWith([['category _sort']])]
    #[TestWith([['category as tag', 'category as label']])]
    #[TestWith([['category as label', 'tag label']])]
    #[TestWith([['category as tag', 'tag']])]
    #[TestWith([['tag', 'category as tag']])]
    #[TestWith([['category as profile', 'profile.age']])]
    #[TestWith([['profile as owner', 'profile.name as person']])]
    #[TestWith([['profile.name as person', 'profile']])]
    #[TestWith([['category', 'category as label']])]
    #[TestWith([['profile..name as person']])]
    #[TestWith([['profile.* as person']])]
    #[TestWith([['category as']])]
    #[TestWith([['   ']])]
    #[TestWith([[null]])]
    public function test_invalid_select_cannot_clear_an_existing_projection(array $fields): void
    {
        $query = $this->esQuery(['category' => 'book'], $client)->select('category as original');
        try {
            $query->select($fields);
            $this->fail('Expected an invalid projection.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $client->calls);
        }
        $this->assertSame('book', $query->first()['original']);
        $this->assertSame(['category'], $client->calls[0]['params']['_source']);
    }

    #[TestWith([QueryBuilder::class, false])]
    #[TestWith([EsQueryBuilderIntegrated::class, true])]
    public function test_empty_columns_fail_before_io_even_with_fallback_enabled(string $builder, bool $cached): void
    {
        $client = new FakeEsClient();
        $query = (new $builder($client, 'test_index', [
            'skip_bootstrap' => true, 'throw_exceptions' => false, 'max_result_window' => 10,
        ]))->withCache($cached)->orderBy('uniqid')->select('status as original');

        foreach ([
            'select' => [], 'get' => [[]], 'first' => [[[], []]], 'find' => [1, []],
            'paginate' => [2, 1, []], 'simplePaginate' => [2, 1, []], 'cursorPaginate' => [2, 1, []],
        ] as $method => $args) {
            try {
                $query->$method(...$args);
                $this->fail("Expected {$method} to reject an empty projection.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('select', $e->getMessage());
                $this->assertSame([], $client->calls);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('select');
        $query->simplePaginate(2, 12, []);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_in_flight_get_projects_using_the_alias_at_request_start(bool $cache): void
    {
        $client = new class extends FakeEsClient {
            public function search(array $params): array
            {
                Fiber::suspend($params['_source']);
                return ['hits' => ['hits' => [['_id' => '1', '_source' => ['name' => 'book']]]]];
            }
        };
        $query = (new QueryBuilder($client, 'test_index', ['skip_bootstrap' => true]))
            ->withCache($cache)->select('name as original');
        $read = new Fiber(fn () => $query->get()->first());
        $this->assertSame(['name'], $read->start());
        $query->select('name as later');
        $read->resume();
        $this->assertSame('book', $read->getReturn()['original'] ?? null);
        $this->assertArrayNotHasKey('later', $read->getReturn());
    }

    public function test_overlapping_scroll_requests_keep_their_own_field_aliases(): void
    {
        $client = new class extends FakeEsClient {
            public function search(array $params): array
            {
                $id = Fiber::suspend($params['_source']);
                return ['_scroll_id' => $id, 'hits' => [
                    'total' => ['value' => 1, 'relation' => 'eq'],
                    'hits' => [['_id' => $id, '_source' => ['name' => 'book']]],
                ]];
            }
        };
        $query = new QueryBuilder($client, 'test_index', ['skip_bootstrap' => true]);
        $read = fn () => $query->scrollPaginate(1, '1m', static fn ($id) => null)->items()[0];
        $query->select('name as first');
        $first = new Fiber($read);
        $this->assertSame(['name'], $first->start());
        $query->select('name as second');
        $second = new Fiber($read);
        $this->assertSame(['name'], $second->start());
        $query->select('name as third');
        $second->resume('b');
        $first->resume('a');
        foreach ([[$first, 'first', 'a'], [$second, 'second', 'b']] as [$fiber, $alias, $id]) {
            $row = $fiber->getReturn();
            $this->assertSame($id, $row['_id']);
            $this->assertSame('book', $row[$alias] ?? null);
            $this->assertArrayNotHasKey('third', $row);
        }
    }

    #[TestWith([['person' => null, 'name' => 'Ada']])]
    #[TestWith([['name' => null, 'person' => 'Ada']])]
    public function test_unexpected_source_collisions_are_detected_in_either_order(array $source): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->esQuery($source)->select('*', 'name as person')->first();
    }
}
