<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class ScrollPaginationTest extends TestCase
{
    #[TestWith([Elasticsearch7Adapter::class])]
    #[TestWith([Elasticsearch8Adapter::class])]
    #[TestWith([Elasticsearch9Adapter::class])]
    public function test_adapters_keep_long_scroll_ids_out_of_sdk_urls(string $adapter): void
    {
        $sdk = new FakeEsClient();
        $client = new $adapter($sdk);
        $id = str_repeat('a', 8192);
        $client->scroll(['scroll_id' => $id, 'scroll' => '1m']);
        $client->clearScroll(['scroll_id' => $id]);
        $client->scroll(['body' => ['scroll_id' => $id, 'scroll' => '1m']]);
        $this->assertSame(['scroll' => '1m', 'body' => ['scroll_id' => $id]], $sdk->calls[0]['params']);
        $this->assertSame(['body' => ['scroll_id' => $id]], $sdk->calls[1]['params']);
        $this->assertSame(['body' => ['scroll_id' => $id, 'scroll' => '1m']], $sdk->calls[2]['params']);
    }

    private function esQuery(FakeEsClient $client, string $scope = 'shop'): QueryBuilder
    {
        return new QueryBuilder($client, 'products', [
            'skip_bootstrap' => true, 'cache_scope' => $scope, 'throw_exceptions' => false,
        ]);
    }

    /** 每个新快照和续页都返回独立的 ID。 */
    private function client(): FakeEsClient
    {
        return new class extends FakeEsClient {
            private int $opened = 0;

            public function search(array $params): array
            {
                parent::search($params);
                $id = 'private' . ++$this->opened;
                return ['_scroll_id' => $id, 'hits' => ['total' => 2, 'hits' => [['_id' => $id . '-1']]]];
            }

            public function scroll(array $params): array
            {
                parent::scroll($params);
                $id = $params['scroll_id'];
                return ['_scroll_id' => $id . '-new', 'hits' => ['total' => 2, 'hits' => [['_id' => $id . '-2']]]];
            }
        };
    }

    public function test_interleaved_queries_do_not_share_scroll_ids_even_for_legacy_page_only_requests(): void
    {
        $client = $this->client();
        $a = $this->esQuery($client)->where('group', 1);
        $b = $this->esQuery($client)->where('group', 2);
        $first = $a->scrollPaginate(1);
        $other = $b->scrollPaginate(1);
        $this->assertNotSame($first->scroll_token, $other->scroll_token);

        request()->merge(['page' => '2']);
        $this->assertSame('private1-2', $a->scrollPaginate(1)->items()[0]['_id']);
        $this->assertSame('private2-2', $b->scrollPaginate(1)->items()[0]['_id']);
        $this->assertSame(['search', 'search', 'scroll', 'clearScroll', 'scroll', 'clearScroll'],
            array_column($client->calls, 'method'));
        $this->assertSame([], session()->get('es_scroll_contexts'));
    }

    public function test_identical_queries_in_different_tabs_require_distinct_tokens_and_return_only_next_links(): void
    {
        $client = $this->client();
        $query = $this->esQuery($client);
        request()->merge(['page' => 1, 'category' => 'chair', 'last_sort' => '[7]']);
        $a = $query->scrollPaginate(1);
        $b = $query->scrollPaginate(1);
        $this->assertNotSame($a->scroll_token, $b->scroll_token);
        $this->assertStringNotContainsString('private', $a->nextPageUrl());
        parse_str(parse_url($a->nextPageUrl(), PHP_URL_QUERY), $params);
        $this->assertSame(['category' => 'chair', 'scroll_token' => $a->scroll_token, 'page' => '2'], $params);
        $this->assertNull($a->url(3));
        $this->assertNull($a->previousPageUrl());

        request()->replace(['page' => 2]);
        $this->reject(fn () => $query->scrollPaginate(1));
        request()->replace($params);
        $end = $query->autoPaginate(1);
        $this->assertSame('private1-2', $end->items()[0]['_id']);
        $this->assertNull($end->scroll_token);
        $this->assertNull($end->previousPageUrl());
        $this->assertNull($end->nextPageUrl());
        $this->assertSame([], $end->toArray()['links']);
        $this->reject(fn () => $query->scrollPaginate(1)); // 已消费的令牌
        request()->replace(['page' => 2]);
        $this->reject(fn () => $query->scrollPaginate(1)); // 不能误用另一窗口
        request()->merge(['scroll_token' => $b->scroll_token]);
        $this->assertSame('private2-2', $query->scrollPaginate(1)->items()[0]['_id']);
        $this->assertSame(['search', 'search', 'scroll', 'clearScroll', 'scroll', 'clearScroll'],
            array_column($client->calls, 'method'));
    }

    public function test_scope_request_alias_user_and_window_must_match_before_consuming_a_token(): void
    {
        $client = $this->client();
        $query = $this->esQuery($client)->select('price as amount');
        $first = $query->scrollPaginate(1);
        request()->merge(['page' => 2, 'scroll_token' => $first->scroll_token]);
        $this->reject(fn () => $this->esQuery($client, 'other')->select('price as amount')->scrollPaginate(1));
        $this->reject(fn () => $this->esQuery($client)->select('price as cost')->scrollPaginate(1));
        $this->reject(fn () => (clone $query)->where('type', 1)->scrollPaginate(1));
        $this->reject(fn () => $query->scrollPaginate(2));
        request()->setUserResolver(fn () => new class {
            public function getAuthIdentifier(): int { return 2; }
        });
        $this->reject(fn () => $query->scrollPaginate(1));
        $this->assertFalse($query->clearScroll($first->scroll_token));
        request()->setUserResolver(fn () => null);
        request()->merge(['scroll_token' => null]);
        $this->reject(fn () => $query->scrollPaginate(1));
        request()->merge(['scroll_token' => $first->scroll_token]);
        request()->merge(['page' => 3]);
        $this->reject(fn () => $query->scrollPaginate(1));
        $this->assertSame(['search'], array_column($client->calls, 'method'));

        $this->assertTrue($query->clearScroll($first->scroll_token));
        $this->assertFalse($query->clearScroll($first->scroll_token));
        $this->assertSame(['scroll_id' => 'private1'], $client->calls[1]['params']);
    }

    public function test_expired_token_does_not_restart_or_send_the_id(): void
    {
        $client = $this->client();
        $query = $this->esQuery($client);
        $first = $query->scrollPaginate(1, '1s');
        $this->travel(2)->seconds();
        request()->merge(['page' => 2, 'scroll_token' => $first->scroll_token]);
        $this->reject(fn () => $query->scrollPaginate(1, '1s'));
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertSame([], session()->get('es_scroll_contexts'));
    }

    #[TestWith([['timed_out' => true]])]
    #[TestWith([['_shards' => ['failed' => 1]]])]
    #[TestWith([['hits' => ['total' => ['value' => 1, 'relation' => 'gte'], 'hits' => [['_id' => 'a']]]]])]
    #[TestWith([['hits' => ['total' => 1, 'hits' => []]]])]
    public function test_incomplete_first_page_is_rejected_and_closed_in_fallback_mode(array $partial): void
    {
        $client = new FakeEsClient([], $partial + ['_scroll_id' => 'latest']);
        try {
            $this->esQuery($client)->scrollPaginate(1);
            $this->fail('Incomplete scroll response accepted.');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(UnexpectedValueException::class, $e->getPrevious());
        }
        $this->assertSame(['search', 'clearScroll'], array_column($client->calls, 'method'));
        $this->assertSame(['scroll_id' => 'latest'], $client->calls[1]['params']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_failure_consumes_context_and_releases_the_latest_available_id(bool $lost): void
    {
        $client = new class([], ['_scroll_id' => 'first', 'hits' => ['total' => 3, 'hits' => [['_id' => 'a']]]]) extends FakeEsClient {
            public bool $lost;

            public function scroll(array $params): array
            {
                parent::scroll($params);
                if ($this->lost) {
                    throw new RuntimeException('Connection lost');
                }
                return ['_scroll_id' => 'second', 'timed_out' => true];
            }
        };
        $client->lost = $lost;
        $query = $this->esQuery($client);
        $first = $query->scrollPaginate(1);
        request()->merge(['page' => 2, 'scroll_token' => $first->scroll_token]);
        $this->reject(fn () => $query->scrollPaginate(1));
        $this->reject(fn () => $query->scrollPaginate(1));
        $this->assertSame(['search', 'scroll', 'clearScroll'], array_column($client->calls, 'method'));
        $this->assertSame(['scroll_id' => $lost ? 'first' : 'second'], $client->calls[2]['params']);
    }

    #[TestWith([0, '1s'])]
    #[TestWith([10001, '1s'])]
    #[TestWith([1, '0s'])]
    #[TestWith([1, '1s', 1])]
    public function test_invalid_windows_do_not_open_a_context(int $size, string $keepAlive, int $offset = 0): void
    {
        $client = $this->client();
        try {
            $this->esQuery($client)->skip($offset)->scrollPaginate($size, $keepAlive);
            $this->fail('Invalid window accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $client->calls);
        }
    }

    private function reject(callable $call): void
    {
        try {
            $call();
            $this->fail('Invalid scroll request accepted.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('ES Scroll Paginate failed', $error->getMessage());
        }
    }
}
