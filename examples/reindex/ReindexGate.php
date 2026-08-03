<?php

declare(strict_types=1);

namespace Examples\Reindex;

/**
 * 切别名前门禁：条数 + 抽样（宿主伪代码骨架，非 autoload）。
 */
final class ReindexGate
{
    /**
     * @param object $client 官方 ES Client
     * @param callable():int $mysqlCount 应同步集合 COUNT(*)
     * @param callable(int $n):list<array{id:int|string,doc:array}> $sampleFromMysql
     * @param list<string> $criticalFields 抽样时逐字段比对的关键字段（含 nested 数组字段）
     */
    public function __construct(
        private object $client,
        private $mysqlCount,
        private $sampleFromMysql,
        private float $countToleranceRatio = 0.0,
        private int $sampleSize = 20,
        private array $criticalFields = ['id', 'uniqid', 'status', 'group', 'product_param'],
    ) {
    }

    /**
     * @return array{ok:bool,reason?:string,es_count?:int,mysql_count?:int}
     */
    public function validate(string $newIndex): array
    {
        $mysqlCount = (int) ($this->mysqlCount)();
        $esCount = $this->countIndex($newIndex);

        $denom = max($mysqlCount, 1);
        $diffRatio = abs($esCount - $mysqlCount) / $denom;
        if ($diffRatio > $this->countToleranceRatio) {
            return [
                'ok' => false,
                'reason' => 'count_mismatch',
                'es_count' => $esCount,
                'mysql_count' => $mysqlCount,
            ];
        }

        $samples = ($this->sampleFromMysql)($this->sampleSize);
        foreach ($samples as $row) {
            $id = (string) $row['id'];
            $expected = $row['doc'];
            $actual = $this->getDocument($newIndex, $id);
            if ($actual === null) {
                return ['ok' => false, 'reason' => 'sample_missing:' . $id];
            }
            foreach ($this->criticalFields as $field) {
                if (!array_key_exists($field, $expected)) {
                    continue;
                }
                if (($actual[$field] ?? null) !== $expected[$field]) {
                    return ['ok' => false, 'reason' => 'sample_mismatch:' . $id . ':' . $field];
                }
            }
        }

        return ['ok' => true, 'es_count' => $esCount, 'mysql_count' => $mysqlCount];
    }

    private function countIndex(string $index): int
    {
        $response = $this->client->count(['index' => $index]);
        $data = is_object($response) && method_exists($response, 'asArray')
            ? $response->asArray()
            : (array) $response;

        return (int) ($data['count'] ?? 0);
    }

    /** @return array<string,mixed>|null */
    private function getDocument(string $index, string $id): ?array
    {
        try {
            $response = $this->client->get(['index' => $index, 'id' => $id]);
        } catch (\Throwable) {
            return null;
        }

        $data = is_object($response) && method_exists($response, 'asArray')
            ? $response->asArray()
            : (array) $response;

        return $data['_source'] ?? null;
    }
}
