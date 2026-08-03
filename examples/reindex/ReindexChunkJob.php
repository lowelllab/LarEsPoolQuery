<?php

declare(strict_types=1);

namespace Examples\Reindex;

/**
 * 单 id 区间灌数 Job 骨架（宿主伪代码，非 autoload）。
 *
 * 落地时改为 Laravel Job，注入 DB / ES / DocumentBuilder。
 *
 * 前提：主键为**单调递增整型**，才能用 [idFrom, idToExclusive) 切分 + 游标推进。
 * UUID / 雪花字符串主键请改用其它切分维度（如 created_at 区间或 CRC32(pk) % N 取模）。
 */
final class ReindexChunkJob
{
    public function __construct(
        public readonly string $runId,
        public readonly string $targetIndex,
        public readonly int $idFrom,
        public readonly int $idToExclusive,
        public readonly int $mysqlChunkSize = 2000,
        public readonly int $esBulkSize = 800,
    ) {
    }

    /**
     * @param object $esClient 官方 ES Client
     * @param callable(int $afterId, int $limit, int $from, int $to): list<array> $fetchProducts
     *        返回主表行；内部应已带业务过滤（如未软删）
     * @param callable(list<int|string> $productIds): array{params:array,attrs:array,prices:array} $fetchChildren
     * @param callable(array $product, array $params, array $attrs, array $prices): array $toDocument
     * @param callable(string $runId, int $indexed): void $onProgress
     */
    public function handle(
        object $esClient,
        callable $fetchProducts,
        callable $fetchChildren,
        callable $toDocument,
        callable $onProgress,
    ): void {
        $afterId = $this->idFrom - 1;
        $indexed = 0;
        $bulkBody = [];

        while (true) {
            $rows = $fetchProducts($afterId, $this->mysqlChunkSize, $this->idFrom, $this->idToExclusive);
            if ($rows === []) {
                break;
            }

            $ids = array_map(static fn (array $r) => $r['id'], $rows);
            $children = $fetchChildren($ids);
            $paramsById = $children['params'] ?? [];
            $attrsById = $children['attrs'] ?? [];
            $pricesById = $children['prices'] ?? [];

            foreach ($rows as $product) {
                $pid = $product['id'];
                $doc = $toDocument(
                    $product,
                    $paramsById[$pid] ?? [],
                    $attrsById[$pid] ?? [],
                    $pricesById[$pid] ?? [],
                );
                $bulkBody[] = ['index' => ['_index' => $this->targetIndex, '_id' => (string) $doc['id']]];
                $bulkBody[] = $doc;
                $afterId = (int) $pid;
                $indexed++;

                if (count($bulkBody) >= $this->esBulkSize * 2) {
                    $this->flushBulk($esClient, $bulkBody);
                    $bulkBody = [];
                }
            }

            if (count($rows) < $this->mysqlChunkSize) {
                break;
            }
        }

        if ($bulkBody !== []) {
            $this->flushBulk($esClient, $bulkBody);
        }

        $onProgress($this->runId, $indexed);
    }

    /** @param list<array|array<string,mixed>> $body */
    private function flushBulk(object $esClient, array $body): void
    {
        $response = $esClient->bulk(['body' => $body]);
        $data = is_object($response) && method_exists($response, 'asArray')
            ? $response->asArray()
            : (array) $response;

        if (!empty($data['errors'])) {
            throw new \RuntimeException('ES bulk reported errors for run ' . $this->runId);
        }
    }
}
