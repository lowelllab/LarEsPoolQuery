<?php

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Iterators\SearchAfterIterator;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use RuntimeException;

class SearchAfterIteratorTest extends TestCase
{
    public function test_initial_cursor_is_a_snapshot_not_a_reference_to_the_builder(): void
    {
        $start = [null, '18446744073709551614'];
        $client = new FakeEsClient([], ['hits' => ['hits' => [
            ['_id' => 'end', 'sort' => [null, '18446744073709551615']],
        ]]]);
        $builder = (new EsQueryBuilderIntegrated($client, 'items', ['skip_bootstrap' => true]))
            ->orderBy('optional')->orderBy('rank')->searchAfter($start);
        $iterator = (new SearchAfterIterator($builder))->setPageSize(1);
        $builder->clearSearchAfter();

        $this->assertTrue($iterator->valid());
        $this->assertSame(['end'], $iterator->current()->pluck('_id')->all());
        $iterator->next();
        $this->assertFalse($iterator->valid());
        $iterator->rewind();
        $this->assertSame(0, $iterator->key());
        $this->assertCount(2, $client->calls);
        foreach ($client->calls as $call) {
            $this->assertSame($start, $call['params']['body']['search_after'] ?? null);
            $this->assertArrayNotHasKey('from', $call['params']);
        }
    }

    public function test_initial_cursor_cannot_hide_an_incompatible_offset(): void
    {
        $client = new FakeEsClient();
        $builder = (new EsQueryBuilderIntegrated($client, 'items', ['skip_bootstrap' => true]))
            ->orderBy('id')->searchAfter([1])->skip(1)->take(1);
        $this->expectException(InvalidArgumentException::class);
        try {
            (new SearchAfterIterator($builder))->rewind();
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_stalled_cursor_cannot_expose_a_previously_delivered_page(): void
    {
        $client = new FakeEsClient([], ['hits' => ['hits' => [
            ['_id' => '2', 'sort' => [2]], ['_id' => '3', 'sort' => [3]],
        ]]]);
        $builder = (new EsQueryBuilderIntegrated($client, 'items', ['skip_bootstrap' => true]))
            ->orderBy('id')->searchAfter([1])->take(1);
        $iterator = new SearchAfterIterator($builder);
        $iterator->rewind();
        $this->assertSame(['2'], $iterator->current()->pluck('_id')->all());
        try {
            $iterator->next();
            $this->fail('A repeated cursor must abort the traversal.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('sort values', $failure->getMessage());
        }
        $this->assertFalse($iterator->valid());
        $this->assertTrue($iterator->current()->isEmpty());
        $this->assertCount(2, $client->calls);
        $iterator->rewind();
        $this->assertTrue($iterator->valid());
        $this->assertSame([1], $client->calls[2]['params']['body']['search_after']);
    }

    public function test_repeated_initial_boundary_aborts_without_implicit_retries(): void
    {
        $client = new FakeEsClient([], ['hits' => ['hits' => [['_id' => '1', 'sort' => [1]]]]]);
        $builder = (new EsQueryBuilderIntegrated($client, 'items', ['skip_bootstrap' => true]))
            ->orderBy('id')->searchAfter([1])->take(1);
        $iterator = new SearchAfterIterator($builder);
        try {
            $iterator->valid();
            $this->fail('The initial cursor is already processed.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('sort values', $failure->getMessage());
        }
        $this->assertFalse($iterator->valid());
        $this->assertCount(1, $client->calls);
    }

    public function test_defaults_page_size_when_limit_missing(): void
    {
        $client = new FakeEsClient([], [
            'hits' => [
                'total' => ['value' => 101],
                'hits' => array_map(fn ($id) => ['_id' => (string) $id, 'sort' => [$id]], range(1, 101)),
            ],
        ]);
        $builder = new EsQueryBuilderIntegrated($client, 'test_index', [
            'skip_bootstrap' => true,
            'cache_enabled' => false,
            'log_queries' => false,
        ]);
        $builder->orderBy('id', 'asc');
        $iterator = new SearchAfterIterator($builder);
        $iterator->rewind();

        $searchCalls = array_values(array_filter($client->calls, fn ($c) => $c['method'] === 'search'));
        $this->assertNotEmpty($searchCalls);
        $this->assertSame(101, $searchCalls[0]['params']['size'] ?? null);
        $this->assertCount(100, $iterator->current());
        $this->assertSame('100', $iterator->current()->last()['_id']);
    }
}
