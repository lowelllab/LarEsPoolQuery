<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Lowell\EsQueryBuilder\Cache\QueryCacheManager;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class TopologyInvalidationTest extends TestCase
{
    public function test_confirmed_creation_tracks_template_and_requested_aliases_without_expiring_unrelated_entries(): void
    {
        $targets = ['logs-2', 'explicit', 'from-template', 'other', WriteCacheInvalidator::TOPOLOGY];
        $this->seedIndexVersions(...$targets);
        foreach ($targets as $name) {
            Cache::forever(QueryCacheManager::mappingKey($name), 0);
        }
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->once())->method('createIndex')->willReturn(['acknowledged' => true]);
        $client->expects($this->once())->method('getAlias')->with(['index' => 'logs-2'])->willReturn([
            'logs-2' => ['aliases' => ['from-template' => [], 'explicit' => []]],
        ]);
        (new IndexManager($client))->create('logs-2', ['aliases' => ['explicit' => []]]);
        foreach ($targets as $offset => $name) {
            $this->assertSame($offset < 3 ? 1 : 0, Cache::get(QueryCacheManager::indexKey($name)));
            $this->assertSame($offset < 3 ? 1 : 0, Cache::get(QueryCacheManager::mappingKey($name)));
        }
    }

    #[TestWith(['denied'])]
    #[TestWith(['empty'])]
    #[TestWith(['malformed'])]
    #[TestWith(['timeout'])]
    #[TestWith(['unacknowledged'])]
    public function test_unknown_bindings_or_creation_status_expire_unlisted_aliases(string $failure): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $create = $client->expects($this->once())->method('createIndex');
        if ($failure === 'timeout') {
            $create->willThrowException(new RuntimeException('Lost response', 504));
        } else {
            $create->willReturn(['acknowledged' => $failure !== 'unacknowledged']);
        }
        $client->expects($this->once())->method('getAlias')->willReturnCallback(static fn () => match ($failure) {
            'denied' => throw new RuntimeException('Forbidden', 403),
            'empty' => [],
            'malformed' => ['logs-2' => ['aliases' => false]],
            default => ['logs-2' => ['aliases' => []]],
        });
        $reader = new FakeEsClient();
        $queries = [];
        foreach ([true, false] as $skip) {
            $queries[] = $q = (new QueryBuilder($reader, 'unlisted', ['skip_bootstrap' => $skip]))->withCache();
            $q->get();
            $q->get();
        }
        $reader->calls = [];
        try {
            (new IndexManager($client))->create('logs-2');
            $this->assertNotContains($failure, ['timeout', 'unacknowledged']);
        } catch (RuntimeException $e) {
            $this->assertContains($failure, ['timeout', 'unacknowledged']);
            $this->assertSame($failure === 'timeout' ? 504 : 0, $e->getCode());
        }
        foreach ($queries as $query) {
            $query->get();
            $query->get();
        }
        $calls = array_count_values(array_column($reader->calls, 'method'));
        $this->assertSame(2, $calls['search']);
        $this->assertSame(1, $calls['getMapping']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_intermediate_binding_cannot_survive_an_alias_round_trip(bool $move): void
    {
        $client = $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
        $client->expects($this->exactly(2))->method('getAlias')->willReturn(['one' => ['aliases' => ['live' => []]]]);
        $client->expects($this->exactly($move ? 2 : 0))->method('updateAliases')->willReturn(['acknowledged' => true]);
        $reader = new FakeEsClient();
        $query = (new QueryBuilder($reader, 'intermediate', ['skip_bootstrap' => true]))->withCache();
        $client->expects($this->once())->method('deleteByQuery')->willReturnCallback(
            static function () use ($client, $query, $move): array {
                if ($move) {
                    $aliases = new AliasManager($client);
                    foreach ([['one', 'intermediate'], ['intermediate', 'one']] as [$from, $to]) {
                        $aliases->update([
                            ['remove' => ['index' => $from, 'alias' => 'live']],
                            ['add' => ['index' => $to, 'alias' => 'live']],
                        ]);
                    }
                }
                // 在第二次切换后、按条件写入完成前，读进程重新缓存中间索引的旧值。
                $query->get();
                $query->get();
                return ['deleted' => 1, 'failures' => [], 'timed_out' => false];
            }
        );
        (new DocumentManager($client))->deleteByQuery('live', ['term' => ['id' => 1]]);
        $query->get();
        $query->get();
        $this->assertCount($move ? 2 : 1, $reader->calls);
    }

    public function test_creation_without_cache_does_not_require_metadata_permissions(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->once())->method('createIndex')->willReturn(['acknowledged' => true]);
        $client->expects($this->never())->method('getAlias');
        $app = Facade::getFacadeApplication();
        try {
            Facade::setFacadeApplication(null);
            (new IndexManager($client))->create('logs-2');
        } finally {
            Facade::setFacadeApplication($app);
        }
    }
}
