<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class FieldAliasTest extends TestCase
{
    private const TEXT = ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]];

    private EsClientInterface $client;
    private IndexManager $indices;
    private AliasManager $aliases;
    private DocumentManager $docs;
    private string $alias;
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $this->client = $this->app->make(EsClientInterface::class);
        $this->indices = $this->app->make(IndexManager::class);
        $this->aliases = $this->app->make(AliasManager::class);
        $this->docs = $this->app->make(DocumentManager::class);
        $this->alias = 'lowell_esqb_test_field_alias_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->created as $index) {
                $this->indices->delete($index);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function create(string $suffix, array $fields): string
    {
        $name = $this->alias . '_' . $suffix;
        $this->indices->create($name, [
            'settings' => ['number_of_replicas' => 0, 'number_of_shards' => 1],
            'mappings' => ['properties' => $fields],
        ]);
        $this->created[] = $name;
        $this->aliases->add($this->alias, $name);
        return $name;
    }

    private function ids(QueryBuilder $query): array
    {
        return $query->get()->pluck('_id')->all();
    }

    public function test_aliases_match_physical_fields_in_queries_sorting_collapse_and_nested_filters(): void
    {
        $index = $this->create('a', [
            'title' => self::TEXT, 'short' => ['type' => 'alias', 'path' => 'title'],
            'exact' => ['type' => 'alias', 'path' => 'title.keyword'],
            'price' => ['type' => 'integer'], 'cost' => ['type' => 'alias', 'path' => 'price'],
            'offers' => ['type' => 'nested', 'properties' => [
                'description' => self::TEXT, 'label' => ['type' => 'alias', 'path' => 'offers.description'],
            ]],
        ]);
        foreach ([1 => 'Red Fox', 2 => 'Red Bird', 3 => 'Red Bird'] as $id => $title) {
            $this->docs->index($index, $id, [
                'title' => $title, 'price' => 4 - $id, 'offers' => [['description' => $title]],
            ], ['refresh' => true]);
        }
        $base = (new QueryBuilder($this->client, $index))->withCache();
        foreach (['short', 'title'] as $field) {
            $this->assertSame(['1'], $this->ids($base->newQuery()->where($field, 'like', 'Red F%')));
            $this->assertSame(['1'], $this->ids($base->newQuery()->where($field, 'match_phrase', 'red fox')));
            $this->assertSame(['1'], $this->ids($base->newQuery()->where($field, 'fox')));
            $this->assertSame(['3', '2'], $this->ids($base->newQuery()->where($field, 'not like', 'Red F%')->orderBy('cost')));
        }
        $this->assertSame(['1'], $this->ids($base->newQuery()->where('exact', 'Red Fox')));
        $this->assertSame(['2', '1'], $this->ids($base->newQuery()->where('cost', '>=', 2)->orderBy('cost')));
        $this->assertSame(['1'], $this->ids($base->newQuery()->whereNested('offers',
            static fn ($q) => $q->where('label', 'like', 'Red F%'))));
        $page = $base->newQuery()->distinct('exact')->orderBy('cost')->paginate(5, 1);
        $this->assertSame(2, $page->total());
        $this->assertSame(['3', '1'], array_column($page->items(), '_id'));
    }

    public function test_alias_retargeting_invalidates_the_mapping_and_preserves_per_source_search_semantics(): void
    {
        $fields = ['title' => self::TEXT, 'summary' => self::TEXT, 'short' => ['type' => 'alias', 'path' => 'title']];
        $a = $this->create('a', $fields);
        $b = $this->create('b', $fields);
        foreach ([$a => 'a', $b => 'b'] as $index => $id) {
            $this->docs->index($index, $id, ['title' => 'Red Fox', 'summary' => 'Blue Bird'], ['refresh' => true]);
        }
        $base = new QueryBuilder($this->client, $this->alias);
        $query = static fn () => $base->newQuery()->withCache()->where('short', 'like', 'Red F%');
        $this->assertSame(2, $query()->count());
        $this->assertEqualsCanonicalizing(['a', 'b'], $this->ids($query()));
        $this->indices->putMapping($b, ['properties' => ['short' => ['type' => 'alias', 'path' => 'summary']]]);
        $this->assertSame(['a'], $this->ids($base->newQuery()->where('short', 'match_phrase', 'red fox')));
        $this->assertSame(['b'], $this->ids($base->newQuery()->where('short', 'match_phrase', 'blue bird')));
        try {
            $query();
            $this->fail('Cannot route a wildcard to two different keyword paths.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('short', $error->getMessage());
        }
        $this->aliases->switchTo($this->alias, $b);
        $this->assertSame([], $this->ids($query()));
        $this->assertSame(['b'], $this->ids($base->newQuery()->where('short', 'like', 'Blue B%')));

        // c 只有真实字段，直接改写成 summary.keyword 会把未声明 short 的 c 也查出来。
        $c = $this->create('c', ['summary' => self::TEXT]);
        $this->docs->index($c, 'c', ['summary' => 'Blue Bird'], ['refresh' => true]);
        $this->assertSame(['b'], $this->ids($base->newQuery()->where('short', 'match_phrase', 'blue bird')));
        try {
            $base->newQuery()->where('short', 'like', 'Blue B%');
            $this->fail('A source without the field alias must not leak into a wildcard query.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('short', $error->getMessage());
        }
        $this->indices->putMapping($c, ['properties' => ['short' => ['type' => 'alias', 'path' => 'summary']]]);
        $this->assertEqualsCanonicalizing(['b', 'c'], $this->ids($base->newQuery()->where('short', 'like', 'Blue B%')));
    }
}
