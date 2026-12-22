<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class IndexMetadataTest extends TestCase
{
    public function test_same_id_in_two_indices_is_distinguishable_in_exports_and_strict_lookups(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $aliases = $this->app->make(AliasManager::class);
        $docs = $this->app->make(DocumentManager::class);
        $alias = 'lowell_esqb_test_identity_' . bin2hex(random_bytes(8));
        $names = [$alias . '_a', $alias . '_b'];
        $created = [];
        try {
            foreach ($names as $i => $name) {
                $indices->create($name, [
                    'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
                    'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
                ]);
                $created[] = $name;
                $aliases->add($alias, $name);
                $docs->index($name, 1, ['rank' => $i + 1, 'hidden' => true], ['refresh' => true]);
            }
            $plain = (new QueryBuilder($client, $alias))->orderBy('rank')->select('rank as n')->withCache()->cacheFullResult();
            $this->assertSame([1, 2], $plain->get()->pluck('n')->all());
            $this->assertSame(['n' => 1, '_id' => '1'], $plain->find(1)->all());
            $this->assertArrayNotHasKey('_index', $plain->paginate(1, 1)->items()[0]);

            $query = (clone $plain)->withIndexMetadata();
            $this->assertSame($names, $query->get()->pluck('_index')->all());
            $this->assertSame($names[1], (clone $query)->skip(1)->take(1)->get()->first()['_index']);
            $this->assertSame($names[0], $query->paginate(1, 1)->items()[0]['_index']);
            $this->assertSame($names[1], $query->simplePaginate(1, 2)->items()[0]['_index']);
            $first = $query->cursorPaginate(1, 1);
            $next = (clone $query)->searchAfter($first->last_sort)->cursorPaginate(1, 2);
            $this->assertSame($names, [$first->items()[0]['_index'], $next->items()[0]['_index']]);
            $this->assertArrayNotHasKey('_index', $plain->get()->first());

            $rows = iterator_to_array($query->pitIterator(1, strict: true));
            $this->assertSame(['1', '1'], array_column($rows, '_id'));
            $this->assertSame($names, array_column($rows, '_index'));
            $this->assertSame([1, 2], array_column($rows, 'n'));
            $this->assertSame([], array_column($rows, 'hidden'));
            $this->assertSame($names[0], (new QueryBuilder($client, $names[0]))->withIndexMetadata()->find(1)->get('_index'));
            try {
                $query->findUnique(1);
                $this->fail('A sorted query must not silently choose a duplicate ID.');
            } catch (UnexpectedValueException $error) {
                $this->assertStringContainsString('multiple documents', $error->getMessage());
            }
            $this->assertNull($query->findUnique('missing'));
            $this->assertSame(['n' => 2, '_id' => '1', '_index' => $names[1]],
                (clone $query)->where('rank', 2)->findUnique(1)->all());

            // 默认会话中的 Scroll 令牌不能在两种输出格式之间串用。拒绝后原令牌仍可继续。
            $snapshot = $query->scrollPaginate(1);
            $this->assertSame($names[0], $snapshot->items()[0]['_index']);
            try {
                request()->replace(['page' => '2', 'scroll_token' => $snapshot->scroll_token]);
                try {
                    $plain->scrollPaginate(1);
                    $this->fail('Scroll accepted a mismatched projection.');
                } catch (RuntimeException $error) {
                    $this->assertStringContainsString('scroll_token', $error->getMessage());
                }
                $this->assertSame($names[1], $query->scrollPaginate(1)->items()[0]['_index']);
            } finally {
                request()->replace([]);
                $query->clearScroll($snapshot->scroll_token);
            }
        } finally {
            foreach ($created as $name) {
                $indices->delete($name);
            }
        }
    }
}
