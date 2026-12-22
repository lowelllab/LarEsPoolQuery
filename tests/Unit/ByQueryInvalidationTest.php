<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\ByQueryException;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class ByQueryInvalidationTest extends TestCase
{
    #[TestWith(['updateByQuery', 'updated'])]
    #[TestWith(['deleteByQuery', 'deleted'])]
    #[TestWith(['updateByQuery', 'updated', false, [['status' => 409]]])]
    #[TestWith(['deleteByQuery', 'deleted', true])]
    public function test_alias_switch_invalidates_both_snapshots_once_even_on_incomplete_writes(
        string $method,
        string $counter,
        bool $timedOut = false,
        array $failures = [],
    ): void {
        $targets = ['live', 'v1', 'reader-v1', 'v2', 'reader-v2', 'shared-reader'];
        $this->seedIndexVersions(...$targets);
        $client = $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
        $index = 'v1';
        $client->expects($this->exactly(2))->method('getAlias')->with(['index' => 'live'])
            ->willReturnCallback(static function () use (&$index): array {
                return [$index => ['aliases' => [
                    'live' => ['filter' => ['term' => ['tenant' => 'A']], 'routing' => 'A'],
                    'reader-' . $index => [],
                    'shared-reader' => [],
                ]]];
            });
        $query = ['term' => ['group' => 'old']];
        $options = ['routing' => 'A'];
        $response = [$counter => 2, 'timed_out' => $timedOut, 'failures' => $failures];
        $client->expects($this->once())->method($method)
            ->willReturnCallback(function (array $params) use (&$index, $query, $response): array {
                $this->assertSame('live', $params['index']);
                $this->assertSame('A', $params['routing']);
                $this->assertSame($query, $params['body']['query']);
                $this->assertTrue($params['refresh']);
                $index = 'v2';
                return $response;
            });

        $docs = new DocumentManager($client, visibility: 'searchable');
        try {
            $actual = $method === 'updateByQuery'
                ? $docs->updateByQuery('live', $query, ['group' => 'new'], $options)
                : $docs->deleteByQuery('live', $query, $options);
            $this->assertFalse($timedOut || $failures !== []);
            $this->assertSame($response, $actual);
        } catch (ByQueryException $error) {
            $this->assertTrue($timedOut || $failures !== []);
            $this->assertSame($response, $error->response);
        }
        foreach ($targets as $target) {
            $this->assertSame(1, Cache::get('es_index_cache_version:' . $target), $target);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_one_failed_snapshot_keeps_known_targets_and_original_write_exception(bool $failBefore): void
    {
        $this->seedIndexVersions('live', 'physical', 'reader');
        $client = $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
        $written = false;
        $client->expects($this->exactly(2))->method('getAlias')
            ->willReturnCallback(static function () use (&$written, $failBefore): array {
                if ($failBefore === !$written) {
                    throw new RuntimeException('Forbidden', 403);
                }
                return ['physical' => ['aliases' => ['live' => [], 'reader' => []]]];
            });
        $failure = new RuntimeException('Lost response', 504);
        $client->expects($this->once())->method('deleteByQuery')
            ->willReturnCallback(static function () use (&$written, $failure): never {
                $written = true;
                throw $failure;
            });
        try {
            (new DocumentManager($client))->deleteByQuery('live', ['term' => ['group' => 'old']]);
            $this->fail('The original exception must propagate.');
        } catch (RuntimeException $error) {
            $this->assertSame($failure, $error);
        }
        foreach (['live', 'physical', 'reader'] as $target) {
            $this->assertSame(1, Cache::get('es_index_cache_version:' . $target), $target);
        }
    }

    public function test_no_cache_host_needs_no_alias_metadata_for_writes_or_refresh(): void
    {
        $client = $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
        $client->expects($this->never())->method('getAlias');
        $client->expects($this->once())->method('deleteByQuery')
            ->willReturn(['deleted' => 2, 'timed_out' => false, 'failures' => []]);
        $client->expects($this->once())->method('refreshIndex')->willReturn(['_shards' => ['failed' => 0]]);
        $app = Facade::getFacadeApplication();
        try {
            Facade::setFacadeApplication(null);
            (new DocumentManager($client))->deleteByQuery('live', ['term' => ['group' => 'old']]);
            (new IndexManager($client))->refresh('live');
        } finally {
            Facade::setFacadeApplication($app);
        }
    }
}
