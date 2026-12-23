<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Illuminate\Pagination\LengthAwarePaginator;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class AutoPaginationBoundaryTest extends TestCase
{
    public function test_page_links_keep_their_own_mode_when_two_tabs_cross_the_threshold(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $docs = $this->app->make(DocumentManager::class);
        $index = 'lowell_esqb_test_auto_' . bin2hex(random_bytes(8));
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0, 'refresh_interval' => '-1'],
            'mappings' => ['properties' => ['rank' => ['type' => 'integer']]],
        ]);
        try {
            $this->insertRanks($client, $index, 1, 200001);
            $indices->refresh($index);
            $query = (new QueryBuilder($client, $index))->withCache(false)->orderBy('rank');
            // 同一版本的普通首页可以为自动选型提供总数，但 Scroll 必须另开快照。
            $cached = (clone $query)->withCache();
            $this->assertSame(200001, $cached->paginate(2, 1)->total());
            $snapshot = $this->read($cached, 200001, [1, 2]);
            $this->assertNotNull($snapshot->scroll_token);
            try {
                // 删除第一条使快照和实时排序错开。第二个窗口的首页恰好还用普通页码。
                $docs->delete($index, 1, ['refresh' => true]);
                $ordinary = $this->read($cached, 200000, [2, 3]);
                $this->assertNull($ordinary->scroll_token);
                $docs->index($index, 200002, ['rank' => 200002], ['refresh' => true]);
                $next = $this->read($query, 200001, [4, 5], $ordinary->nextPageUrl());
                $this->assertNull($next->scroll_token);
                $this->assertNotNull($next->previousPageUrl());

                // 反向跌破阈值。原窗口仍须使用初始快照的总数、位置和令牌。
                $result = $this->app->make(BulkManager::class)->deleteMany($index, [200001, 200002], ['refresh' => true]);
                $this->assertSame(2, $result['succeeded']);
                $below = $this->read($query, 199999, [2, 3]);
                $this->assertNull($below->scroll_token);
                $continued = $this->read($query, 200001, [3, 4], $snapshot->nextPageUrl());
                $this->assertSame($snapshot->scroll_token, $continued->scroll_token);
                $this->assertNull($continued->previousPageUrl());
            } finally {
                $query->clearScroll($snapshot->scroll_token);
            }

            // 当前会话已无 Scroll。普通续页仍可直接跨过阈值。
            $this->insertRanks($client, $index, 200001, 200002);
            $indices->refresh($index);
            $this->assertNull($this->read($query, 200001, [4, 5], $below->nextPageUrl())->scroll_token);
        } finally {
            $indices->delete($index);
        }
    }

    private function read(QueryBuilder $query, int $total, array $expected, ?string $url = null): LengthAwarePaginator
    {
        $input = ['page' => '1'];
        if ($url !== null) {
            parse_str(parse_url($url, PHP_URL_QUERY), $input);
            $this->assertSame('2', $input['page']);
        }
        request()->replace($input);
        $page = $query->autoPaginate(2);
        $this->assertSame($total, $page->total());
        $this->assertSame($expected, array_column($page->items(), 'rank'));
        $this->assertNotNull($page->nextPageUrl());
        return $page;
    }

    /** 分批发送紧凑的 NDJSON，避免构造 20 万条 PHP 数组或逐项解析成功响应。 */
    private function insertRanks(EsClientInterface $client, string $index, int $first, int $last): void
    {
        $body = '';
        for ($n = $first; $n <= $last; ++$n) {
            $body .= '{"create":{"_id":"' . $n . '"}}' . "\n" . '{"rank":' . $n . "}\n";
            if ($n % 5000 !== 0 && $n !== $last) {
                continue;
            }
            $response = $client->raw()->bulk(['index' => $index, 'body' => $body, 'filter_path' => 'errors']);
            $this->assertFalse($response['errors']);
            $body = '';
        }
    }
}
