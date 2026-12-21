<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Fiber;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\ClientCacheScope;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use WeakReference;

final class MetadataCacheTest extends TestCase
{
    private function client(): FakeEsClient
    {
        $client = new class extends FakeEsClient {
            public string $uuid = 'private-cluster';
            public string $type = 'keyword';
            public bool $delay = false;
            public bool $fail = false;

            public function info(): array
            {
                return parent::info() + ['cluster_uuid' => $this->uuid];
            }

            public function getMapping(array $params): array
            {
                parent::getMapping($params);
                $type = $this->type;
                if ($this->delay) {
                    Fiber::suspend();
                }
                if ($this->fail) {
                    throw new RuntimeException('offline');
                }
                return [$params['index'] => ['mappings' => ['properties' => ['title' => ['type' => $type]]]]];
            }
        };
        ClientCacheScope::register($client, ['private-host'], 'private-user', 'private-pass');
        return $client;
    }

    private function operation(QueryBuilder $builder): string
    {
        $dsl = json_decode($builder->where('title', 'Blue')->toSql(), true, flags: JSON_THROW_ON_ERROR);
        return array_key_first($dsl['query']['bool']['must'][0]);
    }

    public function test_lru_touches_hits_and_separates_tenants_indices_and_credentials(): void
    {
        $client = $this->client();
        config(['elasticsearch.query_builder.server_info_cache_max_entries' => '2',
            'elasticsearch.query_builder.mapping_cache_max_entries' => 2]);
        $new = fn ($scope, $index = 'private-index') => new QueryBuilder($client, $index, ['cache_scope' => $scope]);
        $this->assertSame('term', $this->operation($new(1)));
        $client->type = 'text';
        $this->assertSame('match', $this->operation($new('1')));
        $this->assertSame('term', $this->operation($new(1)));
        $new('private-tenant');
        $this->assertSame('term', $this->operation($new(1)));
        $client->type = 'keyword';
        $this->assertSame('term', $this->operation($new('1')));
        $stats = QueryBuilder::metadataCacheStats($client);
        $this->assertStringNotContainsString('private-', serialize($stats));
        foreach ($stats as $cache) {
            $this->assertSame(2, $cache['hits']);
            $this->assertSame(4, $cache['misses']);
            $this->assertSame(2, $cache['entries']);
            $this->assertSame(2, $cache['evictions']);
        }
        $new(1, 'other');
        ClientCacheScope::register($client, ['private-host'], 'private-user', 'changed');
        $new(1, 'other');
        $counts = array_count_values(array_column($client->calls, 'method'));
        $this->assertSame(['info' => 5, 'getMapping' => 6], $counts);
        $ref = WeakReference::create($client);
        unset($client, $new);
        $this->assertNull($ref->get());
    }

    public function test_default_bounds_and_shrinking_capacity_on_hits(): void
    {
        $client = $this->client();
        for ($i = 0; $i < 120; ++$i) {
            new QueryBuilder($client, 'catalog', ['cache_scope' => $i]);
        }
        $stats = QueryBuilder::metadataCacheStats($client);
        $this->assertSame(32, $stats['server_info']['entries']);
        $this->assertSame(64, $stats['mapping']['entries']);
        new QueryBuilder($client, 'catalog', ['cache_scope' => 119,
            'server_info_cache_max_entries' => 1, 'mapping_cache_max_entries' => 1]);
        foreach (QueryBuilder::metadataCacheStats($client) as $cache) {
            $this->assertSame(1, $cache['entries']);
            $this->assertSame(119, $cache['evictions']);
            $this->assertSame(1, $cache['hits']);
        }
    }

    public function test_mapping_expiry_uses_original_deadline_even_on_reused_builders(): void
    {
        $client = $this->client();
        $query = new QueryBuilder($client, 'short', ['mapping_cache_ttl' => '1']);
        $long = new QueryBuilder($client, 'short', ['mapping_cache_ttl' => 600]);
        new QueryBuilder($client, 'long');
        $client->type = 'text';
        usleep(1_010_000);
        $this->assertSame('match', $this->operation($long->newQuery()));
        $this->assertSame('match', $this->operation($query));
        $this->assertSame('match', $this->operation(new QueryBuilder($client, 'long', ['mapping_cache_ttl' => 1])));
        $this->assertSame(2, QueryBuilder::metadataCacheStats($client)['mapping']['expirations']);
    }

    #[TestWith(['server_info_ttl', 'mapping_cache_ttl'])]
    #[TestWith(['server_info_cache_max_entries', 'mapping_cache_max_entries'])]
    public function test_zero_disables_reuse_and_cannot_revive_the_previous_value(string $info, string $mapping): void
    {
        $client = $this->client();
        new QueryBuilder($client, 'test');
        $client->type = 'text';
        foreach ([[$info => 0, $mapping => '0'], []] as $options) {
            $this->assertSame('match', $this->operation(new QueryBuilder($client, 'test', $options)));
        }
        $this->assertSame(['info' => 3, 'getMapping' => 3], array_count_values(array_column($client->calls, 'method')));
    }

    public function test_explicit_probe_expires_other_scopes_after_cluster_switch(): void
    {
        $client = $this->client();
        $a = new QueryBuilder($client, 'test');
        $new = fn () => new QueryBuilder($client, 'test', ['cache_scope' => 'b']);
        $this->assertSame('term', $this->operation($new()));
        $client->uuid = 'other';
        $client->type = 'text';
        $this->assertTrue($a->checkESHealth());
        $this->assertSame('match', $this->operation($new()));
        $this->assertSame(4, QueryBuilder::metadataCacheStats($client)['server_info']['misses']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_slow_mapping_cannot_overwrite_newer_mapping_or_undo_invalidation(bool $invalidate): void
    {
        $client = $this->client();
        $new = fn () => new QueryBuilder($client, 'test');
        $client->delay = true;
        $fiber = new Fiber($new);
        $fiber->start();
        $client->delay = false;
        $client->type = 'text';
        if ($invalidate) {
            QueryBuilder::clearMappingCache('test');
        } else {
            $new();
        }
        $fiber->resume();
        $this->assertSame('match', $this->operation($fiber->getReturn()));
        $this->assertSame('match', $this->operation($new()));
        $this->assertSame(2, QueryBuilder::metadataCacheStats($client)['mapping']['misses']);
    }

    public function test_failed_fetch_leaves_no_placeholder_and_next_request_retries(): void
    {
        $client = $this->client();
        $client->fail = true;
        new QueryBuilder($client, 'test', ['throw_exceptions' => false]);
        $this->assertSame(0, QueryBuilder::metadataCacheStats($client)['mapping']['entries']);
        $client->fail = false;
        $this->assertSame('term', $this->operation(new QueryBuilder($client, 'test')));
    }

    #[TestWith(['mapping_cache_ttl', -1])]
    #[TestWith(['mapping_cache_ttl', null])]
    #[TestWith(['mapping_cache_max_entries', false])]
    #[TestWith(['mapping_cache_max_entries', '2.2'])]
    #[TestWith(['server_info_cache_max_entries', 1.5])]
    #[TestWith(['server_info_cache_max_entries', '1m'])]
    public function test_rejects_bad_limits_before_io(string $key, mixed $value): void
    {
        $client = $this->client();
        $this->expectException(InvalidArgumentException::class);
        try {
            new QueryBuilder($client, 'test', [$key => $value]);
        } finally {
            $this->assertSame([], $client->calls);
        }
    }
}
