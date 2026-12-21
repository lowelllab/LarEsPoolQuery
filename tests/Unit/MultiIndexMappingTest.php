<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class MultiIndexMappingTest extends TestCase
{
    private const KEYWORD = ['type' => 'keyword'];
    private const TEXT = ['type' => 'text', 'fields' => ['keyword' => self::KEYWORD]];

    private function mappings(array $left, array $right): array
    {
        return [
            'old' => ['mappings' => ['properties' => $left]],
            'new' => ['mappings' => ['properties' => $right]],
        ];
    }

    #[TestWith(['='])]
    #[TestWith(['!='])]
    #[TestWith(['<>'])]
    #[TestWith(['like'])]
    #[TestWith(['not like'])]
    #[TestWith(['match_phrase'])]
    public function test_conflicts_fail_before_mutation_in_either_response_order(string $operator): void
    {
        $mapping = $this->mappings(['sku' => self::TEXT], ['sku' => self::KEYWORD]);
        $client = new FakeEsClient();
        $query = new QueryBuilder($client, 'alias', ['skip_bootstrap' => true, 'throw_exceptions' => false]);
        foreach ([$mapping, array_reverse($mapping, true)] as $response) {
            $query->loadFieldMapping($response);
            $before = $query->toDslJson();
            try {
                $query->where('sku', $operator, 'ABC%');
                $this->fail('Incompatible types must not silently select one mapping.');
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString('sku', $error->getMessage());
            }
            $this->assertSame($before, $query->toDslJson());
        }
        $this->assertSame([], $client->calls);
    }

    public function test_missing_fields_and_compatible_types_use_all_indices_without_blocking_explicit_queries(): void
    {
        $mapping = $this->mappings(
            ['sku' => self::TEXT, 'qty' => ['type' => 'integer'], 'old_only' => self::KEYWORD],
            ['sku' => self::KEYWORD, 'qty' => ['type' => 'long'], 'new_only' => self::TEXT],
        );
        foreach ([$mapping, array_reverse($mapping, true)] as $response) {
            $query = new QueryBuilder(new FakeEsClient($response), 'alias', ['like_prefers_keyword_subfield' => false]);
            $query->where('qty', 1)->where('old_only', 'x')->where('new_only', 'y')
                ->where('sku', 'term', 'abc')->whereMatch('sku', 'ABC')->where('sku', 'like', 'ABC%');
            $clauses = json_decode($query->toDslJson(), true)['query']['bool']['must'];
            $this->assertSame(['term' => ['qty' => 1]], $clauses[0]);
            $this->assertSame(['term' => ['old_only' => 'x']], $clauses[1]);
            $this->assertSame(['match' => ['new_only' => 'y']], $clauses[2]);
            $this->assertSame(['term' => ['sku' => 'abc']], $clauses[3]);
            $this->assertSame('ABC', $clauses[4]['match']['sku']['query']);
            $this->assertSame(['wildcard' => ['sku' => 'ABC*']], $clauses[5]);
        }
    }

    public function test_different_keyword_availability_only_affects_automatic_wildcard_targets(): void
    {
        $mapping = $this->mappings(
            ['name' => self::TEXT],
            ['name' => ['type' => 'text', 'search_analyzer' => 'keyword']],
        );
        $client = new FakeEsClient($mapping);
        $query = new QueryBuilder($client, 'alias');
        $query->where('name', 'test');
        $this->assertStringContainsString('"match":{"name":"test"}', $query->toDslJson());
        $explicit = new QueryBuilder($client, 'alias', ['like_prefers_keyword_subfield' => false]);
        $this->assertStringContainsString('"wildcard":{"name":"test*"}', $explicit->where('name', 'like', 'test%')->toDslJson());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('name');
        $query->where('name', 'like', 'test%');
    }

    public function test_nested_conflicts_follow_the_cached_mapping_and_are_cleared_when_switching_index(): void
    {
        $nested = static fn ($type) => ['items' => ['type' => 'nested', 'properties' => ['sku' => $type]]];
        $client = new class($this->mappings($nested(self::TEXT), $nested(self::KEYWORD))) extends FakeEsClient {
            public function getMapping(array $params): array
            {
                $mapping = parent::getMapping($params);
                return $params['index'] === 'alias' ? $mapping : ['old' => $mapping['old']];
            }
        };
        new QueryBuilder($client, 'alias');
        $client->calls = [];
        $query = (new class($client, 'alias') extends QueryBuilder {
            protected function createChildQuery(array $config): QueryBuilder
            {
                return new QueryBuilder($this->client, $this->index, $config);
            }
        })->newQuery();
        $callback = static fn ($nested) => $nested->where('sku', 'like', 'ABC%');
        try {
            $query->whereNested('items', $callback);
            $this->fail('Nested fields must use the fully qualified mapping.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('items.sku', $error->getMessage());
        }
        $this->assertSame(['info'], array_column($client->calls, 'method'));
        $query->from('old')->whereNested('items', $callback);
        $this->assertStringContainsString('"items.sku.keyword":"ABC*"', $query->toDslJson());
    }

    public function test_reused_builders_refresh_once_after_alias_changes_without_replacing_manual_rules(): void
    {
        $mapping = $this->mappings(['sku' => self::TEXT], ['sku' => self::KEYWORD]);
        $client = new class($mapping) extends FakeEsClient {
            public bool $mixed = true;

            public function getMapping(array $params): array
            {
                $mapping = parent::getMapping($params);
                return $this->mixed ? $mapping : ['old' => $mapping['old']];
            }
        };
        $query = new QueryBuilder($client, 'alias');
        $manual = $query->newQuery()->loadFieldMapping(['new' => $mapping['new']]);
        $client->calls = [];
        QueryBuilder::clearMappingCache('unrelated');
        $query->newQuery()->where('qty', 1);
        $this->assertSame([], $client->calls);
        $client->mixed = false;
        QueryBuilder::clearMappingCache('new');
        $child = $query->newQuery()->where(fn ($q) => $q->where('sku', 'like', 'ABC%'));
        $this->assertStringContainsString('"sku.keyword":"ABC*"', $child->toDslJson());
        $this->assertStringContainsString('"sku.keyword":"ABC*"', $query->where('sku', 'like', 'ABC%')->toDslJson());
        $this->assertStringContainsString('"sku":"ABC*"', $manual->where('sku', 'like', 'ABC%')->toDslJson());
        $this->assertSame(['getMapping'], array_column($client->calls, 'method'));
    }
}
