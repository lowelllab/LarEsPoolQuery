<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class QuerySemanticsTest extends TestCase
{
    private function scoped(FakeEsClient $client, bool $force = true): QueryBuilder
    {
        return new class($client, 'test_index', [
            'force_minimum_should_match' => $force, 'skip_bootstrap' => true, 'throw_exceptions' => false,
        ]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $params['body']['query']['bool']['filter'][] = ['range' => ['cost' => ['gte' => 1]]];
                return $params;
            }
        };
    }

    public function test_scope_does_not_turn_required_should_into_an_optional_boost(): void
    {
        $client = new FakeEsClient();
        $query = $this->scoped($client)->orWhere('tenant', 'A')->where('num', 'term', 3, 'must_not');
        $query->get();
        $query->count();
        $query->minimumShouldMatch(0)->get();
        $query->minimumShouldMatch('75%')->get();
        $this->assertSame([1, 1, 0, '75%'], array_map(
            static fn ($call) => $call['params']['body']['query']['bool']['minimum_should_match'], $client->calls
        ));
    }

    #[TestWith(['toDslJson'])]
    #[TestWith(['queryStats'])]
    #[TestWith(['get'])]
    #[TestWith(['count'])]
    #[TestWith(['find', ['1']])]
    #[TestWith(['aggregate', ['sum', 'cost', 'total']])]
    #[TestWith(['paginate', [1, 1]])]
    #[TestWith(['cursorPaginate', [1, 1]])]
    #[TestWith(['simplePaginate', [1, 1]])]
    #[TestWith(['scrollPaginate'])]
    #[TestWith(['pitIterator'])]
    public function test_ambiguous_rewrites_fail_before_preview_cache_and_execution(string $method, array $args = []): void
    {
        $client = new FakeEsClient();
        $query = $this->scoped($client, false)->orWhere('tenant', 'A')->orderBy('num')->withCache();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Ambiguous should');
        try {
            $result = $query->{$method}(...$args);
            if ($result instanceof \Generator) {
                $result->rewind();
            }
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_nested_post_filter_is_checked_but_script_arguments_and_field_names_are_not(): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'test_index', ['skip_bootstrap' => true]) extends QueryBuilder {
            public bool $filter = false;

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                $group = (object) ['bool' => ['must' => ['term' => ['flag' => 1]], 'should' => ['exists' => ['field' => 'a']]]];
                $params['body']['query']['bool']['filter'][] = ['script' => ['script' => [
                    'source' => 'return true', 'params' => ['query' => $group],
                ]]];
                if ($this->filter) {
                    $params['body']['post_filter'] = ['constant_score' => ['filter' => ['nested' => [
                        'path' => 'items', 'query' => $group,
                    ]]]];
                }
                return $params;
            }
        };
        $query->where('bool', 'term', 'should')->get();
        $this->assertCount(1, $client->calls);
        $query->filter = true;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('post_filter');
        $query->count();
    }
}
