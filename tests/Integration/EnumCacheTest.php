<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class EnumCacheTest extends TestCase
{
    public function test_relative_enum_dates_bypass_cache_but_static_enums_share_hits_with_strings(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $index = 'lowell_esqb_test_enum_' . bin2hex(random_bytes(6));
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => ['code' => ['type' => 'keyword'], 'until' => ['type' => 'date']]],
        ]);
        try {
            $docs = $this->app->make(DocumentManager::class);
            $docs->create($index, '1', ['code' => '0', 'until' => '2099-01-01'], ['refresh' => true]);
            $query = (new QueryBuilder($client, $index))->withCache();
            $events = [];
            Telemetry::register($client, ['observer' => static function (array $event) use (&$events): void {
                if ($event['type'] === 'cache') {
                    $events[] = $event;
                }
            }]);
            // 验证每次读取都回源，避免 CI 依赖本机与集群的时间差。
            foreach ([EnumCacheValue::Now, 'now'] as $bound) {
                $dynamic = (clone $query)->where('until', '>', $bound);
                $this->assertSame(['1'], $dynamic->get()->pluck('_id')->all());
                $this->assertSame(1, $dynamic->paginate(5, 1)->total());
            }
            $this->assertSame(array_fill(0, 4, 'bypass'), array_column($events, 'outcome'));
            $this->assertSame(array_fill(0, 4, 'relative_time'), array_column($events, 'reason'));

            $events = [];
            foreach ([EnumCacheValue::Zero, '0'] as $code) {
                $static = (clone $query)->whereIn('code', [$code]);
                $this->assertSame(['1'], $static->get()->pluck('_id')->all());
                $this->assertSame(1, $static->paginate(5, 1)->total());
            }
            $this->assertSame(['miss', 'miss', 'hit', 'hit'], array_column($events, 'outcome'));
        } finally {
            $indices->delete($index);
        }
    }
}

enum EnumCacheValue: string
{
    case Now = 'now';
    case Zero = '0';
}
