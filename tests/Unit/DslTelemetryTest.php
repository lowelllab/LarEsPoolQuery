<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch8Adapter;
use Lowell\EsQueryBuilder\Client\Elasticsearch9Adapter;
use Lowell\EsQueryBuilder\Observability\RequestMonitor;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class DslTelemetryTest extends TestCase
{
    private array $events = [];

    private function monitor(array $options = []): RequestMonitor
    {
        return new RequestMonitor(['observability' => $options + [
            'observer' => function (array $event): void {
                $this->events[] = $event;
            },
        ]]);
    }

    #[TestWith([Elasticsearch7Adapter::class])]
    #[TestWith([Elasticsearch8Adapter::class])]
    #[TestWith([Elasticsearch9Adapter::class])]
    public function test_only_dispatched_queries_report_final_metrics_without_recompilation(string $adapter): void
    {
        $client = new $adapter($sdk = new FakeEsClient(), $this->monitor(['dsl_metrics' => 'true']));
        $query = new class($client, 'private-index', ['skip_bootstrap' => true]) extends QueryBuilder {
            public int $compiled = 0;

            protected function buildParams(bool $count = false): array
            {
                ++$this->compiled;
                $params = parent::buildParams($count);
                $params['body']['query']['bool']['filter'][] = ['term' => ['private-field' => 'private-tenant']];
                return $params;
            }
        };
        $query->whereAttributes(['private-name' => ['private-a', 'private-b']])->orderBy('private-order')->withCache();
        $stats = $query->queryStats();
        $this->assertSame([], $this->events);
        $query->get();
        $query->get();
        $query->count();

        $this->assertSame(3, $query->compiled);
        $this->assertSame(['search', 'count'], array_column($sdk->calls, 'method'));
        $requests = array_values(array_filter($this->events, fn ($event) => $event['type'] === 'request'));
        $this->assertSame(['search', 'count'], array_column($requests, 'operation'));
        foreach ($requests as $i => $event) {
            $this->assertSame(strlen(json_encode($sdk->calls[$i]['params']['body'])), $event['dsl_bytes']);
            $this->assertSame(1, $event['nested_count']);
            $this->assertSame(3, $event['leaf_count']);
            $this->assertSame(2, $event['terms_values']);
            $this->assertSame($stats['max_depth'], $event['max_depth']);
            $this->assertSame($stats['bool_count'], $event['bool_count']);
        }
        $this->assertStringNotContainsString('private-', serialize($this->events));
    }

    #[TestWith(['warn'])]
    #[TestWith(['throw'])]
    public function test_limits_are_visible_even_when_the_query_is_rejected(string $mode): void
    {
        $client = new Elasticsearch8Adapter($sdk = new FakeEsClient(), $this->monitor(['dsl_metrics' => true]));
        $query = (new QueryBuilder($client, 'private-index', [
            'skip_bootstrap' => true,
            'optimization' => ['complexity' => ['max_nested' => 0, 'max_depth' => 1, 'mode' => $mode]],
        ]))->whereAttributes(['color' => ['private-value']]);
        try {
            $query->get();
            $this->assertSame('warn', $mode);
        } catch (InvalidArgumentException $e) {
            $this->assertSame('throw', $mode);
            $this->assertStringContainsString('max_nested', $e->getMessage());
        }
        $this->assertSame($mode === 'warn' ? ['search'] : [], array_column($sdk->calls, 'method'));
        $event = $this->events[0];
        $this->assertSame('query.complexity', $event['operation']);
        $this->assertSame($mode === 'warn' ? 'warn' : 'rejected', $event['outcome']);
        $this->assertSame(2, $event['warning_count']);
        $this->assertSame(1, $event['nested_count']);
        $this->assertStringNotContainsString('private-', serialize($this->events));
    }

    public function test_metrics_are_opt_in_and_skip_custom_serializers_or_invalid_payloads(): void
    {
        $sdk = new FakeEsClient();
        $params = ['body' => ['query' => ['match_all' => (object) []]]];
        (new Elasticsearch8Adapter($sdk, $this->monitor()))->search($params);
        $client = new Elasticsearch8Adapter($sdk, $this->monitor(['dsl_metrics' => true]));
        $extension = new class implements \JsonSerializable {
            public int $calls = 0;
            public function jsonSerialize(): mixed
            {
                ++$this->calls;
                throw new RuntimeException('Unexpected serialization.');
            }
        };
        $client->search(['body' => ['private' => [$extension]]]);
        $client->search(['body' => ['private' => "\xB1"]]);
        $client->search($params + ['scroll' => '1m']);
        $this->assertSame(0, $extension->calls);
        $this->assertSame(4, count($this->events));
        $this->assertSame([1], array_column($this->events, 'leaf_count'));
        $this->assertSame(1, $this->events[3]['leaf_count']);
        $this->expectException(InvalidArgumentException::class);
        $this->monitor(['dsl_metrics' => 'invalid']);
    }
}
