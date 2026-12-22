<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Tests\Support\LostResponse;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Throwable;

final class WriteRetryTest extends TestCase
{
    public function test_lost_scroll_response_does_not_advance_the_cursor_twice(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $index = 'lowell_esqb_test_scroll_loss_' . bin2hex(random_bytes(6));
        $indices = $this->app->make(IndexManager::class);
        $docs = $this->app->make(DocumentManager::class);
        $client = $this->app->make(EsClientInterface::class);
        $indices->create($index, ['settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0]]);
        try {
            foreach ([1, 2, 3] as $id) {
                $docs->index($index, (string) $id, ['num' => $id], ['refresh' => $id === 3]);
            }
            $first = $client->search([
                'index' => $index, 'size' => 1, 'scroll' => '30s', 'body' => ['sort' => [['num' => 'asc']]],
            ]);
            $this->assertSame('1', $first['hits']['hits'][0]['_id']);
            $loss = new LostResponse(live: true);
            $failure = null;
            try {
                // 第二页已在 ES 成功执行，客户端未收到响应。重试将可能读到第三页。
                $loss->client()->scroll(['scroll_id' => $first['_scroll_id'], 'scroll' => '30s']);
            } catch (Throwable $error) {
                $failure = $error;
            }
            $this->assertTrue($loss->dropped, $failure?->getMessage() ?? 'Expected a real ES response.');
            $this->assertNotNull($failure);
            $this->assertSame(1, $loss->attempts);
        } finally {
            try {
                if (isset($first['_scroll_id'])) {
                    $client->clearScroll(['scroll_id' => $first['_scroll_id']]);
                }
            } finally {
                $indices->delete($index);
            }
        }
    }

    public function test_lost_success_response_does_not_duplicate_index_or_exceed_max_docs(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $index = 'lowell_esqb_test_loss_' . bin2hex(random_bytes(6));
        $indices = $this->app->make(IndexManager::class);
        $client = $this->app->make(EsClientInterface::class);
        $indices->create($index, ['settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0]]);
        try {
            $this->loseResponse(fn (DocumentManager $docs) =>
                $docs->index($index, null, ['batch' => 42], ['refresh' => true])
            );
            $this->assertSame(1, $client->count(['index' => $index])['count']);

            $this->app->make(DocumentManager::class)->index($index, 'second', ['batch' => 42], ['refresh' => true]);
            $this->assertSame(2, $client->count(['index' => $index])['count']);
            $this->loseResponse(fn (DocumentManager $docs) =>
                $docs->deleteByQuery($index, ['term' => ['batch' => 42]], ['refresh' => true, 'max_docs' => 1])
            );
            $this->assertSame(1, $client->count(['index' => $index])['count']);
        } finally {
            $indices->delete($index);
        }
    }

    private function loseResponse(callable $write): void
    {
        // 自动 ID 写入与按条件删除都使用 POST，前后的别名元数据 GET 必须正常返回。
        $loss = new LostResponse(live: true, method: 'POST');
        $docs = new DocumentManager($loss->client());
        try {
            $write($docs);
        } catch (Throwable $error) {
            $this->assertTrue($loss->dropped, $error->getMessage());
            $this->assertSame(1, $loss->attempts, 'Only one write may reach ES.');
            return;
        }
        $this->fail('The write returned success even though the original response was lost.');
    }
}
