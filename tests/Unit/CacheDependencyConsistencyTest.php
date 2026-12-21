<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class CacheDependencyConsistencyTest extends TestCase
{
    public function test_count_only_lookup_dependency_invalidates_the_whole_page(): void
    {
        $client = new class extends FakeEsClient {
            public int $total = 1;

            public function getMapping(array $params): array
            {
                return [$params['index'] => ['mappings' => []]];
            }

            public function count(array $params): array
            {
                parent::count($params);
                return ['count' => $this->total];
            }
        };
        $query = new class($client, 'items', ['cache_enabled' => true]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                if ($count) {
                    $params['body']['query']['bool']['filter'][] = ['terms' => [
                        'key' => ['index' => 'acl', 'id' => '42', 'path' => 'keys'],
                    ]];
                }
                return $params;
            }
        };

        $this->assertSame(1, $query->paginate(5, 1)->total());
        $client->total = 2;
        $this->assertSame(1, $query->paginate(5, 1)->total());
        QueryBuilder::clearIndexCache('acl');
        $this->assertSame(2, $query->paginate(5, 1)->total());
        $this->assertSame(2, count(array_keys(array_column($client->calls, 'method'), 'count', true)));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_unresolved_lookup_never_reuses_results_or_replays_search(bool $skip): void
    {
        $client = new class extends FakeEsClient {
            public function getMapping(array $params): array
            {
                if ($params['index'] === 'acl') {
                    throw new RuntimeException('Metadata permission denied.');
                }
                return parent::getMapping($params);
            }
        };
        $query = (new QueryBuilder($client, 'items', ['skip_bootstrap' => $skip]))
            ->whereIn('key', ['index' => 'acl', 'id' => '42', 'path' => 'keys'])->withCache();
        $client->calls = [];
        $query->get();
        $query->get();
        $query->paginate(5, 1);
        $query->paginate(5, 1);
        $this->assertSame(['search', 'search', 'count', 'search', 'count', 'search'], array_column($client->calls, 'method'));
    }

    public function test_failed_bump_forgets_the_version_and_repair_does_not_repeat_on_every_read(): void
    {
        $store = new class extends ArrayStore {
            public bool $failLock = false;

            public function lock($name, $seconds = 0, $owner = null)
            {
                if ($this->failLock) {
                    throw new RuntimeException('Lock unavailable');
                }
                return parent::lock($name, $seconds, $owner);
            }
        };
        $cache = new Repository($store);
        $client = new FakeEsClient();
        ClientCache::register($client, $cache);
        $events = [];
        Telemetry::register($client, ['observer' => static function (array $event) use (&$events): void {
            $events[] = $event;
        }]);
        $query = (new QueryBuilder($client, 'private-index', ['skip_bootstrap' => true]))->withCache();
        $query->get();
        $key = 'es_index_cache_version:private-index';
        $initial = $cache->get($key);
        $store->failLock = true;
        QueryBuilder::clearIndexCacheIn('private-index', $cache, $client);
        $this->assertNull($cache->get($key));
        $store->failLock = false;
        $query->get();
        $version = $cache->get($key);
        $this->assertNotSame($initial, $version);
        $query->get();
        $this->assertSame($version, $cache->get($key));
        $this->assertSame(['miss', 'error', 'recovered', 'miss', 'hit'], array_column($events, 'outcome'));
        $this->assertStringNotContainsString('private-index', serialize($events));
        $this->assertSame(['search', 'search'], array_column($client->calls, 'method'));
    }
}
