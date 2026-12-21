<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use UnexpectedValueException;

final class DistinctCountTest extends TestCase
{
    #[TestWith([0, 0, 0])]
    #[TestWith([0, 3, 1])]
    #[TestWith([1, 2, 2])]
    #[TestWith([3, 0, 3])]
    public function test_missing_values_add_at_most_one_group_in_the_same_request(
        int $cardinality,
        int $missing,
        int $expected,
    ): void {
        $client = new FakeEsClient([], ['aggregations' => [
            'total' => ['value' => $cardinality],
            'missing_group' => ['doc_count' => $missing],
        ]]);
        $query = new QueryBuilder($client, 'products', ['skip_bootstrap' => true]);
        $this->assertSame($expected, $query->where('status', 1)->distinct('optional')->count());
        $this->assertSame(['search'], array_column($client->calls, 'method'));
        $params = $client->calls[0]['params'];
        $this->assertSame(0, $params['size']);
        $this->assertArrayNotHasKey('collapse', $params['body']);
        $this->assertSame([
            'total' => ['cardinality' => ['field' => 'optional', 'precision_threshold' => 40000]],
            'missing_group' => ['missing' => ['field' => 'optional']],
        ], $params['body']['aggs']);
    }

    #[TestWith([1])]
    #[TestWith([0])]
    #[TestWith([5])]
    public function test_group_navigation_uses_actual_hits_even_if_the_estimate_is_wrong(int $estimate): void
    {
        $client = new class extends FakeEsClient {
            public int $estimate;

            public function search(array $params): array
            {
                parent::search($params);
                if (isset($params['body']['aggs'])) {
                    return ['aggregations' => ['total' => ['value' => $this->estimate], 'missing_group' => ['doc_count' => 2]]];
                }
                $groups = [['_id' => '1', '_source' => ['optional' => 0]], ['_id' => '2', '_source' => []]];
                return ['hits' => ['hits' => array_slice($groups, $params['from'], $params['size'])]];
            }
        };
        $client->estimate = $estimate;
        $query = (new QueryBuilder($client, 'products', ['skip_bootstrap' => true]))
            ->withCache()->distinct('optional');
        for ($i = 0; $i < 2; $i++) {
            $page = $query->paginate(1, 1);
            $this->assertSame($estimate + 1, $page->total());
            $this->assertSame(['1'], array_column($page->items(), '_id'));
            $this->assertTrue($page->hasMorePages());
            $this->assertNotNull($page->nextPageUrl());
            $last = $query->paginate(1, 2);
            $this->assertSame($estimate + 1, $last->total());
            $this->assertSame(2, $last->lastPage());
            $this->assertNotNull($last->previousPageUrl());
            $this->assertSame(['2'], array_column($last->items(), '_id'));
            $this->assertFalse($last->hasMorePages());
        }
        $this->assertSame(array_fill(0, 4, 'search'), array_column($client->calls, 'method'));
    }

    #[TestWith([[]])]
    #[TestWith([['missing_group' => ['doc_count' => -1]]])]
    #[TestWith([['missing_group' => ['doc_count' => '1']]])]
    #[TestWith([['missing_group' => ['doc_count' => null]]])]
    #[TestWith([['missing_group' => ['doc_count' => 1]], PHP_INT_MAX])]
    public function test_incomplete_or_invalid_group_counts_cannot_degrade_to_zero(
        array $bucket,
        int $cardinality = 1,
    ): void {
        $client = new FakeEsClient([], ['aggregations' => ['total' => ['value' => $cardinality]] + $bucket]);
        $query = new QueryBuilder($client, 'products', ['skip_bootstrap' => true, 'throw_exceptions' => false]);
        $this->expectException(UnexpectedValueException::class);
        $query->distinct('optional')->count();
    }

    public function test_custom_count_projection_only_consumes_requested_metrics(): void
    {
        $client = new FakeEsClient([], ['aggregations' => [
            'total' => ['value' => 4], 'missing_group' => ['doc_count' => 1],
        ]]);
        $query = new class($client, 'products', ['skip_bootstrap' => true]) extends QueryBuilder {
            public function returnSearchAggrCount(string $field): array
            {
                return ['total' => ['cardinality' => ['field' => $field]]];
            }
        };
        $this->assertSame(4, $query->distinct('optional')->count());
    }
}
