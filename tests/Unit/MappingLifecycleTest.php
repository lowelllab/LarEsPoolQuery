<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class MappingLifecycleTest extends TestCase
{
    #[TestWith(['mapping_cache_ttl'])]
    #[TestWith(['mapping_cache_max_entries'])]
    public function test_disabled_cache_refreshes_once_at_first_inference_per_new_query(string $option): void
    {
        $client = new class extends FakeEsClient {
            public string $type = 'keyword';
            public int $loads = 0;

            public function getMapping(array $params): array
            {
                ++$this->loads;
                return ['physical' => ['mappings' => ['properties' => ['title' => ['type' => $this->type]]]]];
            }
        };
        $base = (new QueryBuilder($client, 'catalog', [$option => '0']))->where('title', 'old');
        $this->assertStringContainsString('"term":{"title":"old"}', $base->toDslJson());
        $query = $base->newQuery()
            ->where(fn ($group) => $group->where('tenant', 'term', 'T'))
            ->whereNestedIn('items', [], 'sku', ['sku1', 'sku2']);
        $this->assertSame(1, $client->loads);
        $client->type = 'text';
        $query->where(fn ($group) => $group->where(fn ($inner) => $inner->where('title', 'first')))
            ->where('title', 'second')->where(fn ($group) => $group->where('title', 'third'));
        $this->assertSame(3, substr_count($query->toDslJson(), '"match":{"title":'));
        $this->assertSame(2, $client->loads);
        $client->type = 'keyword';
        $next = $query->newQuery()->whereArray([['title', '=', 'fourth']], 'must')->where('title', 'fifth');
        $this->assertSame(2, substr_count($next->toDslJson(), '"term":{"title":'));
        $this->assertSame(3, $client->loads);
        $manual = $next->loadFieldMapping(['catalog' => ['mappings' => [
            'properties' => ['title' => ['type' => 'text']],
        ]]])->newQuery()->where('title', 'manual');
        $this->assertStringContainsString('"match":{"title":"manual"}', $manual->toDslJson());
        $this->assertSame(3, $client->loads);
    }

    public function test_fallback_uses_current_target_including_dots_prefix_and_nested_fields(): void
    {
        config(['elasticsearch.prefix' => 'store_', 'es-fields' => [
            'products' => [
                'sku' => ['type' => 'keyword'],
                'created' => ['type' => 'date'],
                'items.code' => ['type' => 'keyword'],
                'items' => ['type' => 'nested', 'properties' => [
                    'title' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]],
                ]],
            ],
            'archive.v1' => ['sku' => ['type' => 'keyword']],
            'store_archive.v1' => ['tag' => ['type' => 'keyword']],
        ]]);
        $client = new FakeEsClient();
        $base = new QueryBuilder($client, 'store_products', ['skip_bootstrap' => true]);
        $query = $base->newQuery()->where('sku', 'A')->whereNested('items',
            fn ($child) => $child->where('code', 'B')->where('title', 'like', 'Blue%'));
        $this->assertStringContainsString('"term":{"sku":"A"}', $query->toDslJson());
        $this->assertStringContainsString('"term":{"items.code":"B"}', $query->toDslJson());
        $this->assertStringContainsString('"items.title.keyword":"Blue*"', $query->toDslJson());
        $query->where('created', ['2025-01-01', '2026-01-01']);
        $this->assertStringContainsString('"range":{"created":', $query->toDslJson());
        $archive = $base->useAlias('store_archive.v1')->where('sku', 'C')->where('tag', 'D');
        $this->assertStringContainsString('"match":{"sku":"C"}', $archive->toDslJson());
        $this->assertStringContainsString('"term":{"tag":"D"}', $archive->toDslJson());
        $unknown = $archive->newQuery()->from('unknown')->where('tag', 'E');
        $this->assertStringContainsString('"match":{"tag":"E"}', $unknown->toDslJson());
        $this->assertSame([], $client->calls);
    }

    public function test_config_fills_missing_fields_without_overriding_live_manual_or_conflicting_mappings(): void
    {
        config(['es-fields.catalog' => [
            'title' => ['type' => 'keyword'], 'code' => ['type' => 'keyword'], 'flag' => ['type' => 'keyword'],
        ]]);
        $first = ['mappings' => ['properties' => ['title' => ['type' => 'text'], 'flag' => ['type' => 'text']]]];
        $client = new FakeEsClient(['one' => $first, 'two' => ['mappings' => [
            'properties' => ['flag' => ['type' => 'keyword']],
        ]]]);
        $query = (new QueryBuilder($client, 'catalog'))->where('title', 'live')->where('code', 'fallback');
        $this->assertStringContainsString('"match":{"title":"live"}', $query->toDslJson());
        $this->assertStringContainsString('"term":{"code":"fallback"}', $query->toDslJson());
        $manual = $query->newQuery()->loadFieldMapping(['one' => $first])->where('flag', 'manual');
        $this->assertStringContainsString('"match":{"flag":"manual"}', $manual->toDslJson());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting mappings');
        $query->where('flag', 'conflict');
    }

    public function test_group_local_overrides_do_not_replace_the_parent_mapping_or_configuration(): void
    {
        config(['es-fields' => [
            'catalog' => ['code' => ['type' => 'text']],
            'archive' => ['code' => ['type' => 'keyword']],
        ]]);
        $client = new FakeEsClient();
        $query = (new QueryBuilder($client, 'catalog'))->where('uniqid', 'first');
        $query->where(fn ($group) => $group->loadFieldMapping(['catalog' => ['mappings' => [
            'properties' => ['uniqid' => ['type' => 'text']],
        ]]])->where('uniqid', 'manual'));
        $query->where(fn ($group) => $group->switchIndex('archive')->where('code', 'archive'));
        $query->where('uniqid', 'parent')->where('code', 'catalog');
        $this->assertStringContainsString('"match":{"uniqid":"manual"}', $query->toDslJson());
        $this->assertStringContainsString('"term":{"code":"archive"}', $query->toDslJson());
        $this->assertStringContainsString('"term":{"uniqid":"parent"}', $query->toDslJson());
        $this->assertStringContainsString('"match":{"code":"catalog"}', $query->toDslJson());
        $this->assertSame('catalog', $query->getCurrentIndex());
    }
}
