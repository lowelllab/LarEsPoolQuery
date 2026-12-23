<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class FieldAliasTest extends TestCase
{
    private const KEYWORD = ['type' => 'keyword'];
    private const TEXT = ['type' => 'text', 'fields' => ['keyword' => self::KEYWORD]];
    private const SHORT = ['type' => 'alias', 'path' => 'title'];

    private function mapping(array ...$sources): array
    {
        return array_map(static fn (array $fields) => ['mappings' => ['properties' => $fields]], $sources);
    }

    public function test_manual_aliases_infer_target_types_but_only_rewrite_real_subfield_paths(): void
    {
        $client = new FakeEsClient();
        $query = new QueryBuilder($client, 'items', ['skip_bootstrap' => true]);
        $query->loadFieldMapping($this->mapping(items: [
            'title' => self::TEXT, 'short' => self::SHORT,
            'exact' => ['type' => 'alias', 'path' => 'title.keyword'],
            'created' => ['type' => 'date'], 'date' => ['type' => 'alias', 'path' => 'created'],
            'offers' => ['type' => 'nested', 'properties' => [
                'description' => self::TEXT, 'label' => ['type' => 'alias', 'path' => 'offers.description'],
            ]],
        ]));
        $query->where('short', 'Red')->where('short', 'match_phrase', 'Red Fox')
            ->where('short', 'like', 'Red F%')->where('exact', 'Red Fox')->where('exact', 'like', 'Red%')
            ->where('date', ['2025-01-01', '2026-01-01'])
            ->whereNested('offers', static fn ($q) => $q->where('label', 'like', 'A%'));
        $must = json_decode($query->toDslJson(), true)['query']['bool']['must'];
        $this->assertSame(['match' => ['short' => 'Red']], $must[0]);
        $this->assertSame(['match_phrase' => ['short' => 'Red Fox']], $must[1]);
        $this->assertSame(['wildcard' => ['title.keyword' => 'Red F*']], $must[2]);
        $this->assertSame(['term' => ['exact' => 'Red Fox']], $must[3]);
        $this->assertSame(['wildcard' => ['exact' => 'Red*']], $must[4]);
        $this->assertSame(['range' => ['date' => ['gte' => '2025-01-01', 'lte' => '2026-01-01']]], $must[5]);
        $this->assertSame(['wildcard' => ['offers.description.keyword' => 'A*']],
            $must[6]['nested']['query']['bool']['must'][0]);
        $this->assertSame([], $client->calls);
    }

    #[TestWith([['label' => self::TEXT, 'short' => ['type' => 'alias', 'path' => 'label']]])]
    #[TestWith([['short' => self::TEXT]])]
    #[TestWith([['title' => self::TEXT]])]
    #[TestWith([['title' => ['type' => 'text'], 'short' => self::SHORT]])]
    public function test_unsafe_subfield_rewrites_never_change_the_query_or_block_native_alias_search(array $other): void
    {
        foreach (['a', 'z'] as $source) {
            $mapping = $this->mapping(base: ['title' => self::TEXT, 'short' => self::SHORT]);
            $mapping[$source] = ['mappings' => ['properties' => $other]];
            $client = new FakeEsClient($mapping);
            $base = new QueryBuilder($client, 'items');
            $query = (new QueryBuilder($client, 'items'))->where('short', 'match_phrase', 'Red Fox');
            $before = $query->toDslJson();
            $this->assertStringContainsString('"match_phrase":{"short":"Red Fox"}', $before);
            foreach (['like', 'not like'] as $operator) {
                try {
                    $query->where('short', $operator, 'Red F%');
                    $this->fail('A wildcard rewrite must target the same field across sources.');
                } catch (InvalidArgumentException $e) {
                    $this->assertStringContainsString('short', $e->getMessage());
                }
                $this->assertSame($before, $query->toDslJson());
            }
            $this->assertStringContainsString('"match":{"short":"Red"}', $base->where('short', 'Red')->toDslJson());
            $explicit = new QueryBuilder($client, 'items', ['like_prefers_keyword_subfield' => false]);
            $this->assertStringContainsString('"wildcard":{"short":"Red*"}', $explicit->where('short', 'like', 'Red%')->toDslJson());
        }
    }

    #[TestWith(['='])]
    #[TestWith(['!='])]
    #[TestWith(['<>'])]
    #[TestWith(['match_phrase'])]
    #[TestWith(['like'])]
    #[TestWith(['not like'])]
    public function test_alias_target_family_conflicts_require_an_explicit_operator(string $operator): void
    {
        $client = new FakeEsClient($this->mapping(
            a: ['title' => self::TEXT, 'short' => self::SHORT],
            b: ['title' => self::KEYWORD, 'short' => self::SHORT],
        ));
        $query = new QueryBuilder($client, 'items', ['throw_exceptions' => false]);
        $this->assertStringContainsString('"term":{"short":"A"}', $query->where('short', 'term', 'A')->toDslJson());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting mappings for field "short"');
        $query->where('short', $operator, 'A');
    }

    public function test_an_unrelated_physical_target_is_not_used_for_alias_inference(): void
    {
        $client = new FakeEsClient($this->mapping(
            a: ['title' => self::TEXT],
            b: ['title' => self::KEYWORD, 'short' => self::SHORT],
        ));
        $query = (new QueryBuilder($client, 'items'))->where('short', 'Red');
        $this->assertStringContainsString('"term":{"short":"Red"}', $query->toDslJson());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mapping type: keyword');
        $query->where('short', 'match_phrase', 'Red');
    }

    public function test_missing_target_cannot_be_borrowed_from_another_source(): void
    {
        $client = new FakeEsClient($this->mapping(
            a: ['short' => self::SHORT],
            b: ['short' => self::SHORT, 'title' => self::TEXT],
        ));
        $query = new QueryBuilder($client, 'items');
        $this->assertStringContainsString('title.keyword', $query->where('title', 'like', 'Red%')->toDslJson());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('short');
        $query->where('short', 'like', 'Red%');
    }

    #[TestWith([['type' => 'alias']])]
    #[TestWith([['type' => 'alias', 'path' => 'missing']])]
    #[TestWith([['type' => 'alias', 'path' => 'short']])]
    #[TestWith([['type' => 'alias', 'path' => 'other']])]
    public function test_invalid_manual_targets_fail_only_for_the_affected_inference(array $alias): void
    {
        $query = new QueryBuilder(new FakeEsClient(), 'items', ['skip_bootstrap' => true]);
        $query->loadFieldMapping($this->mapping(a: ['title' => self::TEXT, 'short' => $alias, 'other' => self::SHORT]));
        $this->assertStringContainsString('title.keyword', $query->where('title', 'like', 'Red%')->toDslJson());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('short');
        $query->where('short', 'Red');
    }
}
