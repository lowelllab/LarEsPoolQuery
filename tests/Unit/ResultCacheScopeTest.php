<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Collection;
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
            'total' => ['value' => 1],
            'hits' => [['_id' => '1', '_source' => ['cost' => 100], 'sort' => [1]]],
        ]], 1);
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
        $this->assertCount(12, $client->calls);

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
