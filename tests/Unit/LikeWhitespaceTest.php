<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class LikeWhitespaceTest extends TestCase
{
    private function builder(array $options = []): QueryBuilder
    {
        return new QueryBuilder(new FakeEsClient(), 'stock', ['skip_bootstrap' => true] + $options);
    }

    #[TestWith([null, null, '*'])]
    #[TestWith([true, null, '* '])]
    #[TestWith(['false', null, '*'])]
    #[TestWith([true, 'false', '*'])]
    #[TestWith([false, 'true', '* '])]
    public function test_default_host_and_constructor_options(mixed $host, mixed $local, string $pattern): void
    {
        if ($host !== null) {
            config(['elasticsearch.query_builder.like_preserve_whitespace' => $host]);
        }
        $query = $this->builder($local === null ? [] : ['like_preserve_whitespace' => $local]);
        $query->where('sku', 'like', '% ')->where('sku', 'not like', '% ');
        $must = json_decode($query->toDslJson(optimized: false), true)['query']['bool']['must'];
        $this->assertSame(['sku' => $pattern], $must[0]['wildcard']);
        $this->assertSame($must[0], $must[1]['bool']['must_not']);
    }

    public function test_nested_and_fresh_queries_escape_the_original_string_exactly_once(): void
    {
        $query = $this->builder(['like_preserve_whitespace' => true]);
        $input = new class implements \Stringable {
            public int $reads = 0;

            public function __toString(): string
            {
                ++$this->reads;
                return "\t *?%_\\ 蓝色 \r\n";
            }
        };
        foreach ([$query, $query->newQuery()] as $i => $builder) {
            $dsl = $builder->whereNested('offers', static fn ($child) => $child->orWhere('sku', 'like', $input))
                ->toDslJson(optimized: false);
            $nested = json_decode($dsl, true)['query']['bool']['must'][0]['nested'];
            $this->assertSame(['offers.sku' => "\t \\*\\?*?\\\\ 蓝色 \r\n"], $nested['query']['bool']['should'][0]['wildcard']);
            $this->assertSame($i + 1, $input->reads);
        }
    }

    #[TestWith(['like', ''])]
    #[TestWith(['like', " \n\t"])]
    #[TestWith(['not like', ' '])]
    #[TestWith(['not like', false])]
    public function test_preserving_spaces_does_not_allow_blank_patterns(string $op, mixed $input): void
    {
        $query = $this->builder(['like_preserve_whitespace' => true, 'throw_exceptions' => false]);
        $this->expectException(InvalidArgumentException::class);
        $query->where('sku', $op, $input);
    }
}
