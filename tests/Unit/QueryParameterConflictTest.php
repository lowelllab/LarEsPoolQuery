<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Generator;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class QueryParameterConflictTest extends TestCase
{
    #[TestWith(['toDslJson'])]
    #[TestWith(['queryStats'])]
    #[TestWith(['get'])]
    #[TestWith(['first'])]
    #[TestWith(['count'])]
    #[TestWith(['count', ['price']])]
    #[TestWith(['aggregate', ['sum', 'price', 'total']])]
    #[TestWith(['find', ['1']])]
    #[TestWith(['paginate'])]
    #[TestWith(['simplePaginate'])]
    #[TestWith(['cursorPaginate'])]
    #[TestWith(['autoPaginate'])]
    #[TestWith(['scrollPaginate'])]
    #[TestWith(['readIteratorPage', [null]])]
    #[TestWith(['pitIterator'])]
    public function test_top_level_q_cannot_override_the_body_query(string $method, array $args = []): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'products', [
            'skip_bootstrap' => true, 'throw_exceptions' => false,
        ]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                return parent::buildParams($count) + ['q' => 'price:[1 TO 2]'];
            }
        };
        $query->where('tenant', 'term', 'A', 'filter')->orderBy('price')->take(1);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('body.query');
        try {
            $result = $query->{$method}(...$args);
            if ($result instanceof Generator) {
                $result->rewind();
            }
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_invalid_rewrite_is_rejected_before_reusing_a_cached_result(): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'products', ['skip_bootstrap' => true]) extends QueryBuilder {
            public bool $inject = false;

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                if ($this->inject) {
                    $params['q'] = '0';
                }
                return $params;
            }

            protected function generateCacheKey(): string
            {
                return 'test-fixed-host-key';
            }
        };
        $query->withCache()->where('q', 'term', 'literal')->get();
        $query->get();
        $this->assertCount(1, $client->calls);
        $query->inject = true;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('body.query');
        try {
            $query->get();
        } finally {
            $this->assertCount(1, $client->calls);
        }
    }

    public function test_search_only_conflict_prevents_a_page_count_request(): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'products', ['skip_bootstrap' => true]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                return parent::buildParams($count) + ($count ? [] : ['q' => '*:*']);
            }
        };
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('body.query');
        try {
            $query->withCache()->paginate(10);
        } finally {
            $this->assertSame([], $client->calls);
        }
    }

    public function test_explicit_query_string_without_a_body_query_remains_available(): void
    {
        $client = new FakeEsClient();
        $query = new class($client, 'products', ['skip_bootstrap' => true]) extends QueryBuilder {
            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                unset($params['body']['query']);
                $params['q'] = 'sku:abc';
                $params['body']['track_total_hits'] = true;
                return $params;
            }
        };
        $query->get();
        $this->assertSame('sku:abc', $client->calls[0]['params']['q']);
        $this->assertArrayNotHasKey('query', $client->calls[0]['params']['body']);
    }
}
