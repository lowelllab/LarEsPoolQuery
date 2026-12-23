<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Pagination\PaginationContext;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use RuntimeException;

final class StandaloneRuntimeTest extends TestCase
{
    public function test_factory_binds_repository_by_client_without_replacing_the_laravel_store(): void
    {
        $host = Cache::getFacadeRoot();
        $repository = new Repository(new ArrayStore());
        $client = EsClientFactory::fromConfig(['cache_repository' => $repository]);
        $this->assertSame($repository, ClientCache::resolve($client));
        $this->assertSame($host, Cache::getFacadeRoot());
        $this->expectException(InvalidArgumentException::class);
        EsClientFactory::fromConfig(['cache_repository' => new ArrayStore()]);
    }

    public function test_writes_invalidate_only_the_clients_repository_and_manual_clear_reaches_both(): void
    {
        $clients = $queries = [];
        foreach (['a', 'b'] as $key) {
            $sdk = new class extends FakeEsClient {
                public int $reads = 0;

                public function search(array $params): array
                {
                    return ['hits' => ['hits' => [['_id' => (string) ++$this->reads]]]];
                }

                public function index(array $params): array
                {
                    return ['_index' => $params['index'], '_id' => $params['id'], 'result' => 'updated'];
                }
            };
            $client = $clients[$key] = new Elasticsearch8Adapter($sdk);
            ClientCache::register($client, new Repository(new ArrayStore()));
            $queries[$key] = (new QueryBuilder($client, 'shared', ['skip_bootstrap' => true]))->withCache();
            $this->assertSame('1', $queries[$key]->get()->first()['_id']);
            $this->assertSame('1', $queries[$key]->get()->first()['_id']);
        }
        (new DocumentManager($clients['a']))->index('shared', '1', ['active' => true]);
        $this->assertSame('2', $queries['a']->get()->first()['_id']);
        $this->assertSame('1', $queries['b']->get()->first()['_id']);
        $this->assertNull(Cache::get('es_index_cache_version:shared'));
        QueryBuilder::clearIndexCache('shared');
        $this->assertSame('3', $queries['a']->get()->first()['_id']);
        $this->assertSame('2', $queries['b']->get()->first()['_id']);
    }

    public function test_cache_failure_never_falls_back_to_an_unrelated_laravel_cache(): void
    {
        $client = new FakeEsClient();
        $query = (new QueryBuilder($client, 'same', ['skip_bootstrap' => true]))->withCache();
        $query->get();
        $query->get();
        $this->assertCount(1, $client->calls);
        ClientCache::register($client, new Repository(new class extends ArrayStore {
            public function get($key)
            {
                throw new RuntimeException('Store offline.');
            }
        }));
        $query->get();
        $this->assertCount(2, $client->calls);
    }

    public function test_pagination_context_separates_link_parameters_from_input_and_cached_rows(): void
    {
        request()->merge(['page' => '42', 'last_sort' => 'not-a-cursor']);
        $client = new FakeEsClient(searchResponse: [
            'hits' => ['total' => 9, 'hits' => [['_id' => 'a', '_source' => []]]],
        ], countValue: 9);
        ClientCache::register($client, new Repository(new ArrayStore()));
        foreach (['first', 'second'] as $path) {
            $context = new PaginationContext('/' . $path, ['tab' => $path], ['page' => '2', 'secret' => 'hidden']);
            $query = new QueryBuilder($client, 'same', [
                'pagination_context' => $context, 'skip_bootstrap' => true, 'cache_enabled' => true,
            ]);
            $page = $query->paginate(1);
            $this->assertSame(2, $page->currentPage());
            $this->assertSame("/{$path}?tab={$path}&page=3", $page->nextPageUrl());
            $this->assertSame('a', $page->items()[0]['_id']);
        }
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertSame(1, $client->calls[0]['params']['from']);
    }

    public function test_non_laravel_scroll_requires_storage_before_dispatch_even_with_fallback_enabled(): void
    {
        $app = Facade::getFacadeApplication();
        $client = new FakeEsClient();
        try {
            Facade::setFacadeApplication(null);
            $query = new QueryBuilder($client, 'same', ['skip_bootstrap' => true, 'throw_exceptions' => false]);
            $this->assertSame(1, $query->paginate()->currentPage());
            $client->calls = [];
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('session');
            $query->scrollPaginate();
        } finally {
            Facade::setFacadeApplication($app);
            $this->assertSame([], $client->calls);
        }
    }

    public function test_custom_scroll_context_serves_the_next_page_and_clears_the_latest_id(): void
    {
        $client = new FakeEsClient(searchResponse: [
            '_scroll_id' => 'latest', 'hits' => ['total' => 2, 'hits' => [['_id' => 'b']]],
        ]);
        $query = new QueryBuilder($client, 'same', [
            'pagination_context' => new PaginationContext('/export', ['page' => 2]),
            'skip_bootstrap' => true,
        ]);
        $id = 'previous';
        $page = $query->scrollPaginate(1, '1m', static function (?string $next = null) use (&$id) {
            return $id = $next ?? $id;
        });
        $this->assertSame(2, $page->currentPage());
        $this->assertSame('b', $page->items()[0]['_id']);
        $this->assertSame('latest', $id);
        $this->assertSame(['scroll', 'clearScroll'], array_column($client->calls, 'method'));
        $this->assertSame('previous', $client->calls[0]['params']['scroll_id']);
        $this->assertSame('latest', $client->calls[1]['params']['scroll_id']);
    }

    public function test_invalid_pagination_context_cannot_trigger_a_query(): void
    {
        $client = new FakeEsClient();
        $this->expectException(InvalidArgumentException::class);
        try {
            (new QueryBuilder($client, 'same', [
                'pagination_context' => ['page' => 2], 'skip_bootstrap' => true,
            ]))->autoPaginate();
        } finally {
            $this->assertSame([], $client->calls);
        }
    }
}
