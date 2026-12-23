<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Elastic\Transport\Serializer\JsonSerializer;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\Elasticsearch7Serializer;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class DslBytesTest extends TestCase
{
    public function test_installed_sdk_preview_limit_and_live_events_agree_at_the_byte_boundary(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_dsl_bytes_' . bin2hex(random_bytes(6));
        $previous = Telemetry::forClient($client);
        $events = [];
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => ['price' => ['type' => 'double'], 'label' => ['type' => 'keyword']]],
        ]);
        try {
            $this->app->make(DocumentManager::class)->index($index, 1, [
                'price' => 3.0, 'label' => '蓝色/β',
            ], ['refresh' => true]);
            Telemetry::register($client, [
                'dsl_metrics' => true,
                'observer' => static function (array $event) use (&$events): void {
                    if (in_array($event['operation'], ['search', 'count', 'query.complexity'], true)) {
                        $events[] = $event;
                    }
                },
            ]);
            foreach ([
                ['price', range(0, 99)],
                ['price', array_map('floatval', range(0, 99))],
                ['price', [-0.0, 0.0, 3.0, 3.5]],
                ['label', ['蓝色/β', '😀']],
            ] as [$field, $values]) {
                $body = ['query' => ['bool' => ['must' => [['terms' => [$field => $values]]]]]];
                $encoded = EsClientFactory::sdkMajor($client) === 7
                    ? (new Elasticsearch7Serializer())->serialize($body)
                    : JsonSerializer::serialize($body, ['remove_null' => false]);
                $size = strlen($encoded);
                $build = static fn (int $limit, string $mode = 'throw') => (new QueryBuilder($client, $index, [
                    'optimization' => ['complexity' => ['max_dsl_bytes' => $limit, 'mode' => $mode]],
                ]))->whereIn($field, $values)->withCache(false);
                $events = [];
                $query = $build($size);
                $this->assertSame($encoded, $query->toDslJson());
                $this->assertSame($size, $query->queryStats()['optimized_bytes']);
                $this->assertSame([], $query->queryStats()['warnings']);
                $this->assertSame([], $events);
                $this->assertSame(['1'], $query->get()->pluck('_id')->all());
                $this->assertSame(1, $build($size + 1)->count());
                $this->assertSame(1, $build($size - 1, 'warn')->count());
                $rejected = $build($size - 1);
                $warning = sprintf('max_dsl_bytes exceeded (%d > %d)', $size, $size - 1);
                $this->assertSame([$warning], $rejected->queryStats()['warnings']);
                try {
                    $rejected->get();
                    $this->fail('The body was one byte over the limit.');
                } catch (InvalidArgumentException $error) {
                    $this->assertStringContainsString($warning, $error->getMessage());
                }
                $this->assertSame(
                    ['search', 'count', 'query.complexity', 'count', 'query.complexity'],
                    array_column($events, 'operation'),
                );
                $this->assertSame(['success', 'success', 'warn', 'success', 'rejected'], array_column($events, 'outcome'));
                $this->assertSame(array_fill(0, 5, $size), array_column($events, 'dsl_bytes'));
            }
        } finally {
            Telemetry::register($client, $previous);
            $indices->delete($index);
            QueryBuilder::clearMappingCache($index);
        }
    }
}
