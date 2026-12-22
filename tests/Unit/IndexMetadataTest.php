<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use UnexpectedValueException;

final class IndexMetadataTest extends TestCase
{
    private const HIT = ['_id' => '0', '_index' => 'catalog_v2', '_source' => ['sku' => 'A']];

    #[TestWith(['find'])]
    #[TestWith(['findUnique'])]
    public function test_string_wildcard_replaces_existing_projection_but_default_columns_inherit_it(string $lookup): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 1, 'hits' => [self::HIT]]]);
        $query = (new QueryBuilder($client, 'catalog'))->select('sku as item');
        $this->assertSame('A', $query->{$lookup}(0)->get('item'));
        $this->assertSame('A', $query->{$lookup}(0, '*')->get('sku'));
        $this->assertSame('A', $query->{$lookup}(0, ['*'])->get('item'));
    }

    public function test_opt_in_adds_the_physical_source_without_changing_default_or_cached_projections(): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 1, 'hits' => [self::HIT]]], 1);
        $query = (new QueryBuilder($client, 'catalog'))->withCache()->cacheFullResult()->select('sku as item');
        $client->calls = [];
        foreach ([false, true, true, false] as $enabled) {
            $row = $query->withIndexMetadata($enabled)->get()->first();
            $this->assertSame($enabled, array_key_exists('_index', $row));
            $this->assertSame($enabled ? 'catalog_v2' : null, $row['_index'] ?? null);
            $this->assertSame('A', $row['item']);
            $this->assertSame('0', $row['_id']);
        }
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));
        $this->assertArrayNotHasKey('_index', $query->withIndexMetadata()->newQuery()->first());
        $this->assertSame('catalog_v2', $query->find(0)->get('_index'));
    }

    public function test_unique_search_keeps_routing_scope_and_projection_and_ignores_the_existing_cursor(): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => ['value' => 1, 'relation' => 'eq'], 'hits' => [self::HIT]]]);
        $query = new class($client, 'catalog') extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['routing'] = 'a';
                $params['body']['post_filter'] = ['term' => ['tenant' => 'a']];
                return $params;
            }
        };
        $query->withIndexMetadata()->orderBy('n')->searchAfter([3])->take(2)->where('active', 'term', true);
        $snapshot = $query->toDslJson();
        $client->calls = [];
        $result = $query->findUnique(0, 'sku as item');
        $this->assertSame(['item' => 'A', '_id' => '0', '_index' => 'catalog_v2'], $result->all());
        $this->assertSame($snapshot, $query->toDslJson());
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $params = $client->calls[0]['params'];
        $this->assertSame('a', $params['routing']);
        $this->assertSame(['term' => ['tenant' => 'a']], $params['body']['post_filter']);
        $this->assertTrue($params['body']['track_total_hits']);
        $this->assertFalse($params['allow_partial_search_results']);
        $this->assertSame(1, $params['size']);
        $this->assertArrayNotHasKey('search_after', $params['body']);
        $this->assertSame(['0'], $params['body']['query']['bool']['filter'][0]['ids']['values']);
        $this->assertArrayHasKey('must', $params['body']['query']['bool']);
        $this->assertSame(['sku'], $params['body']['_source']);
    }

    #[TestWith([2, 1])]
    #[TestWith([null, 1])]
    #[TestWith([['relation' => 'gte', 'value' => 1], 1])]
    #[TestWith([['value' => 1], 1])]
    #[TestWith([0, 1])]
    #[TestWith([1, 0])]
    #[TestWith([1, 2])]
    public function test_unique_search_rejects_ambiguous_or_unconfirmed_results(mixed $total, int $count): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => $total, 'hits' => array_fill(0, $count, self::HIT)]]);
        $this->expectException(UnexpectedValueException::class);
        (new QueryBuilder($client, 'test_index', ['throw_exceptions' => false]))->findUnique(0);
    }

    public function test_unique_search_confirms_a_miss_and_respects_host_filtering(): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 0, 'hits' => []]]);
        $this->assertNull((new QueryBuilder($client, 'test_index'))->findUnique('0'));
        $client = new FakeEsClient([], ['hits' => ['total' => 1, 'hits' => [self::HIT]]]);
        $query = new class($client, 'catalog') extends QueryBuilder {
            protected function processResults(array $response)
            {
                return new Collection();
            }
        };
        $this->assertNull($query->withIndexMetadata()->findUnique('0'));
    }

    public function test_unique_lookup_rejects_grouping_before_search(): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'catalog');
        $this->expectException(InvalidArgumentException::class);
        $query->distinct('group')->findUnique(0);
    }

    #[TestWith(['_id'])]
    #[TestWith(['_index'])]
    #[TestWith(['duplicate'])]
    public function test_unique_lookup_rejects_changed_or_duplicated_identity(string $change): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 1, 'hits' => [self::HIT]]]);
        $query = new class($client, 'catalog') extends QueryBuilder {
            public string $change;

            protected function processResults(array $response)
            {
                $row = parent::processResults($response)->first();
                return new Collection($this->change === 'duplicate' ? [$row, $row] : [[$this->change => 'other'] + $row]);
            }
        };
        $query->change = $change;
        $this->expectException(UnexpectedValueException::class);
        $query->withIndexMetadata($change === '_index')->findUnique(0);
    }

    #[TestWith(['scroll', true])]
    #[TestWith(['scroll', false])]
    #[TestWith(['search_after', true])]
    #[TestWith(['search_after', false])]
    public function test_cursor_does_not_accept_a_second_pagination_protocol(string $option, bool $iterator): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'catalog') extends QueryBuilder {
            public string $option;

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                if (!$count) {
                    $params[$this->option] = $this->option === 'scroll' ? '1m' : [0];
                }
                return $params;
            }
        };
        $query->option = $option;
        $query->orderBy('rank')->take(2);
        $client->calls = [];
        try {
            $iterator ? $query->readIteratorPage(null) : $query->cursorPaginate(2, 1);
            $this->fail('The mixed cursor should have been rejected.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_cursor_rejects_a_rewritten_physical_source_even_when_id_and_sort_match(): void
    {
        $client = new FakeEsClient([], ['hits' => ['hits' => [self::HIT + ['sort' => [2]]]]]);
        $query = new class($client, 'catalog') extends QueryBuilder {
            protected function processResults(array $response)
            {
                return parent::processResults($response)->map(fn (array $row) => ['_index' => 'other'] + $row);
            }
        };
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('_index');
        $query->withIndexMetadata()->orderBy('rank')->take(2)->readIteratorPage(null);
    }

    #[TestWith([null, []])]
    #[TestWith(['', []])]
    #[TestWith(['catalog_v2', ['_index' => 'business']])]
    public function test_index_metadata_must_be_present_and_cannot_overwrite_a_business_field(?string $index, array $source): void
    {
        $hit = ['_id' => '0', '_index' => $index, '_source' => $source];
        $client = new FakeEsClient([], ['hits' => ['hits' => [$hit]]]);
        $this->expectException(UnexpectedValueException::class);
        (new QueryBuilder($client, 'catalog'))->withIndexMetadata()->get();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_metadata_projection_conflicts_are_rejected_before_search(bool $first): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'catalog', ['skip_bootstrap' => true]);
        $this->expectException(InvalidArgumentException::class);
        if ($first) {
            $query->withIndexMetadata()->select('sku as _index');
        } else {
            $query->select('sku as _index')->withIndexMetadata();
        }
    }
}
