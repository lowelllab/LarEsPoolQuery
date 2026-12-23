<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Lowell\EsQueryBuilder\Cache\ClientCache;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use RuntimeException;

final class ScriptFieldProjectionTest extends TestCase
{
    private function client(int $total = 1): FakeEsClient
    {
        return new FakeEsClient([], [
            '_scroll_id' => 'snapshot',
            'hits' => ['total' => $total, 'hits' => [[
                '_id' => '1', '_index' => 'items-v1', '_source' => ['name' => 'a'], 'sort' => [1],
                'fields' => ['first' => [1], 'second' => [2]],
            ]]],
        ], $total);
    }

    private function projectionQuery(FakeEsClient $client, array $names): QueryBuilder
    {
        $query = new class($client, 'items', ['skip_bootstrap' => true, 'throw_exceptions' => true]) extends QueryBuilder {
            protected function resultCacheScope(): ?string
            {
                return 'reader';
            }

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                if (!$count) {
                    // 宿主统一追加字段，实际请求不随显式声明变化。
                    $params['body']['script_fields'] = [
                        'first' => ['script' => ['source' => '1']],
                        'second' => ['script' => ['source' => '2']],
                    ];
                }
                return $params;
            }
        };
        $query->withCache()->cacheStrategy('short')->select('name as label')->withIndexMetadata()->orderBy('id');
        foreach ($names as $name) {
            $query->addScriptField($name, ['source' => $name === 'first' ? '1' : '2']);
        }
        return $query;
    }

    #[TestWith(['get'])]
    #[TestWith(['full'])]
    #[TestWith(['page'])]
    #[TestWith(['cursor'])]
    public function test_identical_requests_cache_by_declared_name_set_within_the_same_scope(string $mode): void
    {
        $client = $this->client();
        $sets = [[], ['first'], ['second'], ['first', 'second'], ['second', 'first']];
        foreach (array_merge($sets, array_reverse($sets)) as $step => $names) {
            $query = $this->projectionQuery($client, $names);
            $row = match ($mode) {
                'get' => $query->get()->first(),
                'full' => $query->cacheFullResult()->take($step < 4 ? 5 : 1)->get()->first(),
                'page' => $query->paginate(1, 1)->items()[0],
                'cursor' => $query->cursorPaginate(1, 1)->items()[0],
            };
            $expected = array_intersect_key(['first' => [1], 'second' => [2]], array_flip($names));
            $this->assertSame($expected ?: null, $row['_fields'] ?? null);
            $this->assertSame(['a', 'items-v1'], [$row['label'], $row['_index']]);
        }
        $searches = array_values(array_filter($client->calls, fn ($call) => $call['method'] === 'search'));
        $this->assertCount(4, $searches);
        foreach ($searches as $search) {
            $this->assertSame($searches[0]['params'], $search['params']);
        }
    }

    public function test_legacy_key_is_reused_only_for_requests_without_extra_fields(): void
    {
        $client = $this->client();
        ClientCache::register($client, $cache = new Repository(new ArrayStore()));
        $plain = (new QueryBuilder($client, 'items', ['skip_bootstrap' => true]))
            ->withCache()->select('name as label')->withIndexMetadata();
        $injected = $this->projectionQuery($client, []);
        foreach ([$plain, $injected] as $query) {
            $search = (new ReflectionMethod(QueryBuilder::class, 'preparedParams'))->invoke($query);
            $data = (new ReflectionMethod(QueryBuilder::class, 'cacheKeyData'))->invoke($query, ['search' => $search]);
            $data['aliases'] = ['aliases' => ['name' => 'label'], 'include_index' => true];
            $old = (new ReflectionMethod(QueryBuilder::class, 'queryCacheKey'))->invoke($query, $data);
            $cache->put($old, ['items' => [['_id' => 'legacy']]], 60);
        }
        $this->assertSame('legacy', $plain->get()->first()['_id']);
        $this->assertSame('1', $injected->get()->first()['_id']);
        $this->assertSame(['search'], array_column($client->calls, 'method'));
    }

    public function test_scroll_token_rejects_another_projection_without_consuming_the_original(): void
    {
        $client = $this->client(2);
        $query = $this->projectionQuery($client, []);
        $token = $query->scrollPaginate(1)->scroll_token;
        request()->merge(['page' => 2, 'scroll_token' => $token]);
        try {
            $this->projectionQuery($client, ['first'])->scrollPaginate(1);
            $this->fail('A different script projection must not reuse a Scroll snapshot.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('mismatched scroll_token', $error->getMessage());
        }
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $this->assertArrayNotHasKey('_fields', $query->scrollPaginate(1)->items()[0]);
    }
}
