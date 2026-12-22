<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class SharedMappingVersionTest extends TestCase
{
    /** 模拟另一进程更新共享键，不改变当前进程的 mappingRevision。 */
    private function reader(?int ...$versions): QueryBuilder
    {
        $store = $this->createMock(Store::class);
        $store->expects($this->exactly(count($versions)))->method('get')
            ->with(QueryCacheManager::mappingKey('catalog'))->willReturn(...$versions);
        $store->expects($this->never())->method('forever');
        $client = new class extends FakeEsClient {
            private int $mappingLoads = 0;

            public function getMapping(array $params): array
            {
                $caption = ['type' => 'text'];
                if (++$this->mappingLoads > 1) {
                    $caption['fields']['keyword'] = ['type' => 'keyword'];
                }
                return ['catalog' => ['mappings' => ['properties' => ['caption' => $caption]]]];
            }
        };
        ClientCache::register($client, new Repository($store));
        return new QueryBuilder($client, 'catalog');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_first_shared_mapping_change_is_visible_once_per_query(bool $explicitFirst): void
    {
        $reader = $this->reader(null, 1, 1);
        $query = $reader->newQuery();
        if ($explicitFirst) {
            $query->where('tenant', 'term', 'A');
        }
        $query->where('caption', 'like', 'Red%')->where('caption', 'Blue')
            ->where(fn ($child) => $child->where('caption', 'like', 'Sky%'));
        $this->assertSame(2, substr_count($query->toDslJson(), '"caption.keyword"'));
        $fresh = $query->newQuery()->where('tenant', 'term', 'A')->where('caption', 'like', 'Red%');
        $this->assertStringContainsString('"caption.keyword"', $fresh->toDslJson());
    }

    public function test_missing_version_stays_read_only_and_does_not_reload_mapping(): void
    {
        $reader = $this->reader(null, null);
        $reader->where('caption', 'like', 'Blue%')->where('caption', 'like', 'Red%');
        $this->assertStringNotContainsString('caption.keyword', $reader->toDslJson());
    }

    public function test_empty_and_explicit_groups_do_not_consume_the_first_version_check(): void
    {
        $reader = $this->reader(null, 1);
        $reader->where(static function (): void {});
        $reader->where(fn ($child) => $child->where('tenant', 'term', 'A'));
        $reader->whereNestedIn('items', [], 'sku', ['A', 'B']);
        $reader->where('caption', 'like', 'Red%');
        $this->assertStringContainsString('caption.keyword', $reader->toDslJson());
    }

    public function test_rejected_condition_does_not_pin_the_wrong_generation(): void
    {
        $reader = $this->reader(null, null, 1);
        try {
            $reader->where('caption', ['Red', 'Blue']);
            $this->fail('Equality on a text field must reject a list.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('caption', $error->getMessage());
        }
        $reader->where('caption', 'like', 'Red%');
        $this->assertStringContainsString('caption.keyword', $reader->toDslJson());
    }
}
