<?php

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Support\Facades\Log;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use RuntimeException;
use Throwable;

/** @internal 管理 Scroll 会话。自定义存储回调负责保证翻页顺序。 */
final class ScrollPaginator
{
    public function __construct(private readonly EsClientInterface $client)
    {
    }

    public function fetch(int $page, string $scroll, callable $firstPage, $store): array
    {
        if ($page === 1) {
            $response = $firstPage();
        } else {
            if (is_callable($store)) {
                $scrollId = $store();
            } else {
                $expectedPage = (int) session()->get('es_scroll_page', 0) + 1;
                if ($page !== $expectedPage) {
                    throw new RuntimeException(
                        "Scroll pagination is sequential only: expected page {$expectedPage}, got {$page}. Restart from page 1.",
                        400
                    );
                }
                $scrollId = session()->get('es_scroll_id');
            }
            if (!$scrollId) {
                throw new RuntimeException('Scroll ID not found. Please start from page 1.');
            }
            $response = $this->client->scroll(['scroll_id' => $scrollId, 'scroll' => $scroll]);
        }

        // Elasticsearch 可以为每一页返回新的 scroll_id。
        if (is_callable($store)) {
            $store($response['_scroll_id']);
        } else {
            session()->put('es_scroll_id', $response['_scroll_id']);
            session()->put('es_scroll_page', $page);
        }
        return $response;
    }

    public function clear($scrollId): bool
    {
        try {
            $this->client->clearScroll(['scroll_id' => $scrollId]);
            return true;
        } catch (Throwable $e) {
            Log::error('Failed to clear scroll: ' . $e->getMessage());
            return false;
        }
    }
}
