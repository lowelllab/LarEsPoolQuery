<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class NestedFiltersTest extends TestCase
{
    public function test_attribute_values_share_one_terms_query_but_different_attributes_keep_separate_nested_scopes(): void
    {
        $client = new FakeEsClient();
        $query = new QueryBuilder($client, 'test_index');
        $values = array_map(fn (int $id) => "color-{$id}", range(1, 100));
        $this->assertSame($query, $query->whereAttributes([
            '颜色' => [...$values, 'color-1'],
            '材质' => ['实木'],
        ]));

        $filters = json_decode($query->toSql(), true)['query']['bool']['filter'];
        $this->assertCount(2, $filters);
        foreach ([['颜色', $values], ['材质', ['实木']]] as $i => [$name, $expected]) {
            $nested = $filters[$i]['nested'];
            $this->assertSame('product_param', $nested['path']);
            $this->assertSame([
                ['term' => ['product_param.name_cn.keyword' => $name]],
                ['terms' => ['product_param.value_cn.keyword' => $expected]],
            ], $nested['query']['bool']['filter']);
        }
        $this->assertSame(['info', 'getMapping'], array_column($client->calls, 'method'));
    }

    public function test_nested_in_preserves_types_and_places_negation_outside_the_nested_scope(): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'products', ['skip_bootstrap' => true]);
        $this->assertSame($query, $query->whereNestedIn(
            'options',
            ['id' => 0, 'options.archived' => false],
            'options.value',
            [1 => 0, 3 => '0', 4 => false, 9 => 0, 12 => '0', 15 => false],
            'must_not'
        ));
        $nested = json_decode($query->toSql(), true)['query']['bool']['must_not'][0]['nested'];
        $this->assertSame('options', $nested['path']);
        $this->assertSame([
            ['term' => ['options.id' => 0]],
            ['term' => ['options.archived' => false]],
            ['terms' => ['options.value' => [0, '0', false]]],
        ], $nested['query']['bool']['filter']);
    }

    public function test_nested_in_can_filter_a_single_field_without_fixed_conditions(): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'products', ['skip_bootstrap' => true]);
        $query->whereNestedIn('variants', [], 'sku', ['B', 'A', 'B']);
        $dsl = json_decode($query->toSql(), true);
        $nested = $dsl['query']['bool']['filter'][0]['nested'];
        $this->assertSame('variants', $nested['path']);
        $this->assertSame(['B', 'A'], $nested['query']['bool']['filter'][0]['terms']['variants.sku']);
    }

    #[TestWith(['specs'])]
    #[TestWith(['variants.specs'])]
    public function test_legacy_callbacks_can_nest_custom_attributes_at_relative_or_absolute_paths(string $path): void
    {
        $client = new FakeEsClient();
        $query = new EsQueryBuilderIntegrated($client, 'products', ['skip_bootstrap' => true]);
        $query->whereNested('variants', function (EsQueryBuilderIntegrated $variant) use ($path) {
            $variant->where('sku', 'term', 'A', 'filter')
                ->whereAttributes(['size' => ['L', 'M']], $path, 'variants.specs.key', 'val');
        }, 'filter');

        $variant = json_decode($query->toSql(), true)['query']['bool']['filter'][0]['nested'];
        $filters = $variant['query']['bool']['filter'];
        $this->assertSame(['term' => ['variants.sku' => 'A']], $filters[0]);
        $this->assertSame('variants.specs', $filters[1]['nested']['path']);
        $this->assertSame([
            ['term' => ['variants.specs.key' => 'size']],
            ['terms' => ['variants.specs.val' => ['L', 'M']]],
        ], $filters[1]['nested']['query']['bool']['filter']);
        $this->assertSame([], $client->calls);
    }

    public function test_multi_field_queries_qualify_fields_once_and_keep_boosts_and_escaping(): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'products', ['skip_bootstrap' => true]);
        $query->whereNested('variants', function (QueryBuilder $variant) {
            $variant->whereNested('variants.specs', function (QueryBuilder $spec) {
                $fields = ['title^2', 'variants.specs.text', 'tags.*'];
                $spec->whereMultiMatch('wood', $fields)
                    ->whereQueryString('a+b', $fields)
                    ->where('title', 'multi_match', ['query' => 'x', 'fields' => ['title']]);
            });
        });
        $variant = json_decode($query->toSql(), true)['query']['bool']['must'][0]['nested'];
        $spec = $variant['query']['bool']['must'][0]['nested'];
        $must = $spec['query']['bool']['must'];
        $fields = ['variants.specs.title^2', 'variants.specs.text', 'variants.specs.tags.*'];
        $this->assertSame($fields, $must[0]['multi_match']['fields']);
        $this->assertSame($fields, $must[1]['query_string']['fields']);
        $this->assertSame('a\\+b', $must[1]['query_string']['query']);
        $this->assertSame(['variants.specs.title'], $must[2]['multi_match']['fields']);
    }

    #[TestWith([[]])]
    #[TestWith([['title', ' ']])]
    #[TestWith([['title', null]])]
    public function test_nested_search_rejects_invalid_explicit_field_lists(array $fields): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'products', ['skip_bootstrap' => true]);
        $this->expectException(InvalidArgumentException::class);
        $query->whereNested('variants', fn (QueryBuilder $q) => $q->whereMultiMatch('wood', $fields));
    }

    public static function invalidFilters(): array
    {
        return [
            'no attributes' => ['whereAttributes', [[]]],
            'blank name' => ['whereAttributes', [[' ' => [1]]]],
            'list of names' => ['whereAttributes', [[['red']]]],
            'scalar instead of array' => ['whereAttributes', [['color' => 'blue']]],
            'second empty group' => ['whereAttributes', [['color' => ['blue'], 'size' => []]]],
            'blank path' => ['whereNestedIn', [' ', [], 'value', [1]]],
            'blank field' => ['whereNestedIn', ['specs', [], '', [1]]],
            'invalid boolean' => ['whereNestedIn', ['specs', [], 'value', [1], 'and']],
            'empty list' => ['whereNestedIn', ['specs', [], 'value', []]],
            'null candidate' => ['whereNestedIn', ['specs', [], 'value', [1, null]]],
            'blank candidate' => ['whereNestedIn', ['specs', [], 'value', [' ']]],
            'array candidate' => ['whereNestedIn', ['specs', [], 'value', [['name' => 'blue']]]],
            'non-finite number' => ['whereNestedIn', ['specs', [], 'value', [INF]]],
            'blank condition field' => ['whereNestedIn', ['specs', ['' => 'color'], 'value', ['blue']]],
            'invalid condition value' => ['whereNestedIn', ['specs', ['key' => ['color']], 'value', ['blue']]],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_leave_the_original_query_unchanged(string $method, array $args): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'products', ['skip_bootstrap' => true]);
        $before = $query->where('status', 'term', 1)->toSql();
        $this->expectException(InvalidArgumentException::class);
        try {
            $query->$method(...$args);
        } finally {
            $this->assertSame($before, $query->toSql());
        }
    }
}
