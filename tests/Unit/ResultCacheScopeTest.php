<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Collection;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ResultCacheScopeTest extends TestCase
{
    private function client(): FakeEsClient
    {
        return new FakeEsClient([], ['hits' => [
            'total' => ['value' => 1, 'relation' => 'eq'],
            'hits' => [['_id' => '1', '_source' => ['cost' => 100], 'sort' => [1]]],
        ]], 1);
    }

    #[TestWith(['disabled'])]
    #[TestWith(['no_full'])]
    #[TestWith(['no_full_with_explicit_write'])]
    public function test_full_result_opt_out_skips_warmed_slices_but_keeps_page_cache_until_new_query(string $mode): void
    {
        $client = new class extends FakeEsClient {
            public array $costs = [10, 20, 30];

            public function search(array $params): array
            {
                parent::search($params);
                $window = array_slice($this->costs, $params['from'] ?? 0, $params['size'] ?? 10);
                return ['hits' => [
                    'total' => ['value' => count($this->costs), 'relation' => 'eq'],
                    'hits' => array_map(static fn ($cost) => [
                        '_id' => (string) $cost, '_source' => ['cost' => $cost],
                    ], $window),
                ]];
            }
        };
        $store = new class extends ArrayStore {
            public int $fullReads = 0;

            public function get($key): mixed
            {
                if (str_starts_with($key, 'items:full:')) {
                    ++$this->fullReads;
                }
                return parent::get($key);
            }
        };
        ClientCache::register($client, new Repository($store));
        $config = ['skip_bootstrap' => true, 'cache_enabled' => true, 'cache_prefix' => 'items:'];
        $writer = new QueryBuilder($client, 'items', $config);
        $this->assertSame([10, 20, 30], $writer->cacheFullResult()->take(3)->get()->pluck('cost')->all());
        $client->costs = [11, 22, 33];
        $client->calls = [];
        $store->fullReads = 0;

        $reader = new QueryBuilder($client, 'items', $config);
        $this->assertSame([10], $reader->take(1)->get()->pluck('cost')->all());
        $this->assertSame([], $client->calls);
        $this->assertSame(1, $store->fullReads);

        match ($mode) {
            'disabled' => $reader->cacheFullResult(false),
            'no_full' => $reader->cacheStrategy('no_full'),
            'no_full_with_explicit_write' => $reader->cacheStrategy('no_full')->cacheFullResult(),
        };
        $reader->skip(1);
        $this->assertSame([22], $reader->get()->pluck('cost')->all());
        $this->assertSame([22], $reader->get()->pluck('cost')->all());
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertSame(1, $store->fullReads);

        // 选择尚未缓存的窗口，确保命中的是预热的完整结果。
        $fresh = $reader->newQuery()->skip(2)->take(1);
        $this->assertSame([30], $fresh->get()->pluck('cost')->all());
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertSame(2, $store->fullReads);
    }

    #[TestWith(['get'])]
    #[TestWith(['full'])]
    #[TestWith(['page'])]
    #[TestWith(['cursor'])]
    public function test_custom_processing_without_a_scope_bypasses_processed_results(string $mode): void
    {
        $client = $this->client();
        $config = ['skip_bootstrap' => true, 'cache_scope' => 'tenant-a'];
        $base = new QueryBuilder($client, 'items', $config);
        $masked = new class($client, 'items', $config) extends EsQueryBuilderIntegrated {
            public bool $showCost = false;

            protected function processResults(array $response): Collection
            {
                $rows = parent::processResults($response);
                return $this->showCost ? $rows : $rows->map(fn ($row) => array_diff_key($row, ['cost' => true]));
            }
        };
        $read = static function (QueryBuilder $query, int $limit = 1) use ($mode): array {
            $query = (clone $query)->orderBy('id')->withCache()->cacheFullResult($mode === 'full');
            return match ($mode) {
                'get' => $query->get()->first(),
                'full' => $query->take($limit)->get()->first(),
                'page' => $query->paginate(1, 1)->items()[0],
                'cursor' => $query->cursorPaginate(1, 1)->items()[0],
            };
        };

        $this->assertSame(100, $read($base, 10)['cost']);
        $this->assertArrayNotHasKey('cost', $read($masked));
        $masked->showCost = true;
        $this->assertSame(100, $read($masked)['cost']);
        $masked->showCost = false;
        $this->assertArrayNotHasKey('cost', $read($masked));
        $this->assertSame(100, $read($base)['cost']);
        $this->assertCount(4, array_filter($client->calls, fn ($call) => $call['method'] === 'search'));
    }

    public function test_explicit_policy_scopes_are_evaluated_per_read_and_isolate_concrete_classes(): void
    {
        $client = $this->client();
        $config = ['skip_bootstrap' => true, 'cache_enabled' => true];
        $query = new class($client, 'items', $config) extends QueryBuilder {
            public string $role = 'reader';

            protected function resultCacheScope(): ?string
            {
                return $this->role;
            }

            protected function processResults(array $response): Collection
            {
                return parent::processResults($response)->map(fn ($row) => ['role' => $this->role]);
            }
        };
        foreach (['reader', 'admin', 'reader', ' ', ' '] as $role) {
            $query->role = $role;
            $this->assertSame($role, $query->get()->first()['role']);
            $this->assertSame($role, $query->paginate(1, 1)->items()[0]['role']);
        }
        // 只有第二次 reader 命中缓存。空白策略无法标识输出，每次必须回源。
        $this->assertCount(8, $client->calls);

        $other = new class($client, 'items', $config) extends QueryBuilder {
            protected function resultCacheScope(): ?string
            {
                return 'reader';
            }

            protected function processResults(array $response): Collection
            {
                return parent::processResults($response)->map(fn ($row) => ['other' => true]);
            }
        };
        $this->assertSame(['other' => true], $other->get()->first());
    }
}
