<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Fiber;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use RuntimeException;

final class DefaultRepositoryRecoveryTest extends TestCase
{
    private function manager(?ArrayStore $store = null): object
    {
        $manager = new class(new Repository($store ?? new ArrayStore())) {
            public bool $offline = false;
            public int $calls = 0;

            public function __construct(public ?Repository $repository)
            {
            }

            public function store(): ?Repository
            {
                ++$this->calls;
                if ($this->offline) {
                    throw new RuntimeException('Private cache endpoint unavailable');
                }
                return $this->repository;
            }
        };
        Cache::swap($manager);
        return $manager;
    }

    public function test_store_resolution_failure_reports_once_and_repairs_before_returning_a_cached_result(): void
    {
        $manager = $this->manager();
        $sdk = new class extends FakeEsClient {
            public int $writes = 0;
            public int $reads = 0;

            public function index(array $params): array
            {
                ++$this->writes;
                return ['_index' => $params['index'], 'result' => 'updated'];
            }

            public function search(array $params): array
            {
                ++$this->reads;
                return ['hits' => ['hits' => [['_id' => '1', '_source' => ['version' => $this->writes]]]]];
            }
        };
        $client = new Elasticsearch8Adapter($sdk);
        $tasks = $signals = [];
        ClientCache::onInvalidationFailure($client, static function (string $target) use (&$tasks): void {
            $tasks[] = $target;
            throw new RuntimeException('Queue unavailable');
        });
        Telemetry::register($client, ['observer' => static function (array $event) use (&$signals): void {
            if ($event['operation'] === 'cache.invalidate') {
                $signals[] = $event;
            }
        }]);
        $index = 'private-tenant';
        $query = (new QueryBuilder($client, $index, ['skip_bootstrap' => true]))->withCache();
        $read = static fn () => $query->get()->first()['version'];
        $this->assertSame([0, 0], [$read(), $read()]);
        $manager->offline = true;
        $this->assertSame('updated', (new DocumentManager($client))->index($index, 1, ['version' => 1])['result']);
        $this->assertFalse(QueryBuilder::retryCacheInvalidation($client, $index));
        $this->assertSame(1, $read());
        $manager->offline = false;
        $this->assertSame([1, 1], [$read(), $read()]);
        $this->assertSame(1, $sdk->writes);
        $this->assertSame(3, $sdk->reads);
        $this->assertSame([$index], $tasks);
        $this->assertSame(['error', 'pending'], array_column($signals, 'outcome'));
        $this->assertSame('repository', $signals[0]['error_type']);
        $this->assertStringNotContainsString($index, serialize($signals));
        $this->assertStringNotContainsString('Private cache', serialize($signals));
    }

    public function test_a_missing_bound_repository_preserves_mapping_changes_and_isolates_clients(): void
    {
        $manager = $this->manager();
        $repository = $manager->repository;
        $client = new Elasticsearch8Adapter(new FakeEsClient());
        $tasks = [];
        ClientCache::onInvalidationFailure($client, static function (string $target) use (&$tasks): void {
            $tasks[] = $target;
        });
        $repository->forever(QueryCacheManager::mappingKey('catalog'), 3);
        $repository->forever(QueryCacheManager::indexKey('catalog'), 5);
        $manager->repository = null;
        WriteCacheInvalidator::metadataChanged($client, 'catalog', '0', 'catalog');
        $this->assertSame(['catalog', '0'], $tasks);
        WriteCacheInvalidator::invalidateFor($client, 'catalog', 'products');
        $manager->repository = $repository;
        $this->assertSame($repository, ClientCache::resolve(new FakeEsClient()));
        $this->assertSame(5, $repository->get(QueryCacheManager::indexKey('catalog')));
        $this->assertSame($repository, ClientCache::resolve($client));
        $this->assertSame($repository, ClientCache::resolve($client));
        $this->assertSame(4, $repository->get(QueryCacheManager::mappingKey('catalog')));
        $this->assertSame(6, $repository->get(QueryCacheManager::indexKey('catalog')));
        $this->assertIsInt($repository->get(QueryCacheManager::indexKey('0')));
        $this->assertIsInt($repository->get(QueryCacheManager::mappingKey('0')));
        $this->assertIsInt($repository->get(QueryCacheManager::indexKey('products')));
        $this->assertNull($repository->get(QueryCacheManager::mappingKey('products')));
    }

    public function test_an_explicit_repository_bypasses_the_failing_host(): void
    {
        $manager = $this->manager();
        $manager->offline = true;
        $client = new Elasticsearch8Adapter(new FakeEsClient());
        $repository = new Repository(new ArrayStore());
        ClientCache::register($client, $repository);
        $this->assertTrue(ClientCache::hasCache($client));
        WriteCacheInvalidator::invalidateFor($client, 'catalog');
        $this->assertSame($repository, ClientCache::resolve($client));
        $this->assertSame(0, $manager->calls);
        $this->assertIsInt($repository->get(QueryCacheManager::indexKey('catalog')));
    }

    public function test_an_unconfigured_host_does_not_create_a_repair_task_or_signal_a_failure(): void
    {
        $client = new Elasticsearch8Adapter(new FakeEsClient());
        $events = [];
        ClientCache::onInvalidationFailure($client, static function (string $target) use (&$events): void {
            $events[] = $target;
        });
        Telemetry::register($client, ['observer' => static function (array $event) use (&$events): void {
            $events[] = $event;
        }]);
        $app = Facade::getFacadeApplication();
        try {
            Facade::setFacadeApplication(null);
            $this->assertFalse(ClientCache::hasCache($client));
            WriteCacheInvalidator::metadataChanged($client, 'catalog');
        } finally {
            Facade::setFacadeApplication($app);
        }
        $this->assertSame([], $events);
        $this->assertNull(ClientCache::resolve($client)->get(QueryCacheManager::indexKey('catalog')));
    }

    public function test_a_resolved_but_still_unavailable_store_cannot_revive_the_previous_cache_version(): void
    {
        $store = new class extends ArrayStore {
            public bool $offline = true;

            public function lock($name, $seconds = 0, $owner = null)
            {
                if ($this->offline) {
                    throw new RuntimeException('No lock');
                }
                return parent::lock($name, $seconds, $owner);
            }

            public function forget($key)
            {
                throw new RuntimeException('Cannot remove version');
            }
        };
        $manager = $this->manager($store);
        $key = QueryCacheManager::indexKey('catalog');
        $manager->repository->forever($key, 7);
        $client = new Elasticsearch8Adapter(new FakeEsClient());
        $tasks = [];
        ClientCache::onInvalidationFailure($client, static function (string $target) use (&$tasks): void {
            $tasks[] = $target;
        });
        $manager->offline = true;
        WriteCacheInvalidator::invalidateFor($client, 'catalog');
        $manager->offline = false;
        $this->assertNull(ClientCache::resolve($client));
        $store->offline = false;
        $this->assertSame(8, ClientCache::resolve($client)->get($key));
        $this->assertSame(8, QueryCacheManager::version($key, $manager->repository));
        $this->assertSame(['catalog'], $tasks);
    }

    public function test_a_repair_cannot_clear_a_concurrent_write_or_expose_unconfirmed_versions(): void
    {
        $manager = $this->manager(new class extends ArrayStore {
            public function forever($key, $value)
            {
                if (Fiber::getCurrent() !== null) {
                    Fiber::suspend('repairing');
                }
                return parent::forever($key, $value);
            }
        });
        $key = QueryCacheManager::indexKey('catalog');
        $manager->repository->forever($key, 1);
        $client = new Elasticsearch8Adapter(new FakeEsClient());
        $manager->offline = true;
        WriteCacheInvalidator::invalidateFor($client, 'catalog');
        $manager->offline = false;
        $repair = new Fiber(static fn () => ClientCache::resolve($client));
        $this->assertSame('repairing', $repair->start());
        $this->assertNull(ClientCache::resolve($client));
        $manager->offline = true;
        WriteCacheInvalidator::metadataChanged($client, 'catalog');
        $manager->offline = false;
        $repair->resume();
        $this->assertNull($repair->getReturn());
        $this->assertSame(3, ClientCache::resolve($client)->get($key));
        $this->assertIsInt($manager->repository->get(QueryCacheManager::mappingKey('catalog')));
    }
}
