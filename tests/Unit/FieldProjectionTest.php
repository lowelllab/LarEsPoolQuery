<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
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

    #[TestWith([['person' => null, 'name' => 'Ada']])]
    #[TestWith([['name' => null, 'person' => 'Ada']])]
    public function test_unexpected_source_collisions_are_detected_in_either_order(array $source): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->esQuery($source)->select('*', 'name as person')->first();
    }
}
