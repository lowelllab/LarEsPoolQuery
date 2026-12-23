<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class PageConsistencyTest extends TestCase
{
    private const HIT = ['_id' => '1', 'sort' => [1], '_source' => ['rank' => 1]];

    public static function invalidPages(): iterable
    {
        foreach (['paginate', 'autoPaginate', 'cursorPaginate'] as $method) {
            foreach ([
                'missing' => [],
                'lower bound' => ['total' => ['value' => 1, 'relation' => 'gte']],
                'unknown relation' => ['total' => ['value' => 1]],
                'non-integer' => ['total' => '1'],
                'negative' => ['total' => -1],
                'extra' => ['total' => 0],
                'truncated' => ['total' => 2],
                'empty' => ['total' => 1, 'hits' => []],
            ] as $reason => $bad) {
                yield "$method $reason" => [$method, $bad + ['hits' => [self::HIT]]];
            }
        }
    }

    #[DataProvider('invalidPages')]
    public function test_invalid_page_is_never_returned_or_cached(string $method, array $hits): void
    {
        $client = new class([], ['hits' => ['total' => ['value' => 1, 'relation' => 'eq'], 'hits' => [self::HIT]]]) extends FakeEsClient {
            public array $bad;

            public function search(array $params): array
            {
                $good = parent::search($params);
                return count($this->calls) === 1 ? ['hits' => $this->bad] : $good;
            }
        };
        $client->bad = $hits;
        $query = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true, 'throw_exceptions' => false]))
            ->orderBy('rank')->withCache();
        try {
            $query->$method(2);
            $this->fail('An incomplete page cannot be reported as a successful read.');
        } catch (RuntimeException $error) {
            $this->assertInstanceOf(UnexpectedValueException::class, $error->getPrevious());
        }
        $this->assertSame(1, $query->$method(2)->total());
        $this->assertSame(['1'], array_column($query->$method(2)->items(), '_id'));
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));
    }

    public function test_numeric_cursor_round_trip_accepts_integral_float_as_the_same_position(): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 1, 'hits' => []]]);
        $query = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true]))->orderBy('rank')->searchAfter([1.0]);
        request()->replace(['last_sort' => '[1]']);
        $page = $query->cursorPaginate(2);
        $this->assertSame(1, $page->total());
        $this->assertFalse($page->hasMorePages());
        $this->assertSame([1], $client->calls[0]['params']['body']['search_after']);
    }

    public function test_shared_scope_retains_routing_post_filter_and_projection(): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 1, 'hits' => [self::HIT]]], 99);
        $query = new class($client, 'items', ['skip_bootstrap' => true]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['routing'] = 'tenant';
                $params['body']['post_filter'] = ['term' => ['active' => true]];
                $params['body']['track_total_hits'] = false;
                return $params;
            }
        };
        $query->orderBy('rank')->select(['rank'])->withCache();
        $this->assertSame(1, $query->paginate(2, 1)->total());
        $this->assertSame(1, $query->autoPaginate(2)->items()[0]['rank']);
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $params = $client->calls[0]['params'];
        $this->assertTrue($params['body']['track_total_hits']);
        $this->assertSame('tenant', $params['routing']);
        $this->assertSame(['term' => ['active' => true]], $params['body']['post_filter']);
        $this->assertSame(['rank'], $params['body']['_source']);
    }

    #[TestWith(['index'])]
    #[TestWith(['routing'])]
    #[TestWith(['preference'])]
    public function test_distinct_count_scope_is_executed_once_on_cache_miss(string $option): void
    {
        $client = new FakeEsClient([], ['hits' => ['total' => 1, 'hits' => [self::HIT]]], 42);
        $query = new class($client, 'items', ['skip_bootstrap' => true]) extends QueryBuilder {
            public string $option;

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                if ($count) {
                    $params[$this->option] = 'other';
                }
                return $params;
            }
        };
        $query->option = $option;
        $query->withCache();
        $this->assertSame(42, $query->autoPaginate(2)->total());
        $this->assertSame(42, $query->autoPaginate(2)->total());
        $this->assertSame(['count', 'search'], array_column($client->calls, 'method'));
        $this->assertSame('other', $client->calls[0]['params'][$option]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_auto_scroll_never_exposes_or_caches_a_discarded_page(bool $preheat): void
    {
        $client = new class extends FakeEsClient {
            public function search(array $params): array
            {
                parent::search($params);
                $scroll = isset($params['scroll']);
                return [
                    '_scroll_id' => 'snapshot',
                    'hits' => ['total' => $scroll ? 200002 : 200001, 'hits' => [['_id' => $scroll ? 'new' : 'old']]],
                ];
            }
        };
        $query = new class($client, 'items', ['skip_bootstrap' => true]) extends QueryBuilder {
            public object $processed;

            protected function resultCacheScope(): ?string
            {
                return 'page-test';
            }

            protected function processResults(array $response)
            {
                $this->processed->ids[] = $response['hits']['hits'][0]['_id'];
                return parent::processResults($response);
            }
        };
        $query->processed = (object) ['ids' => []];
        $query->withCache()->orderBy('rank');
        if ($preheat) {
            $this->assertSame(200001, $query->paginate(1)->total());
        }
        $page = $query->autoPaginate(1);
        $this->assertSame(200002, $page->total());
        $this->assertSame('new', $page->items()[0]['_id']);
        $this->assertNotNull($page->scroll_token);
        $this->assertSame($preheat ? ['old', 'new'] : ['new'], $query->processed->ids);
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));
        $this->assertSame('old', $query->paginate(1)->items()[0]['_id']);
        $this->assertCount($preheat ? 2 : 3, $client->calls);
        $this->assertTrue($query->clearScroll($page->scroll_token));
    }
}
