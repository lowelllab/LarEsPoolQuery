<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Advanced;

use Generator;
use InvalidArgumentException;
use LogicException;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use Lowell\EsQueryBuilder\Query\QueryValidator;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/** 使用同一个 PIT 和 search_after 逐页读取快照，不使用普通查询缓存。 */
final class PointInTime
{
    private const CONFLICTS = [
        'index', 'routing', 'preference', 'pit', 'keep_alive', 'from', 'size', 'search_after',
        'scroll', 'slice', 'collapse', 'terminate_after', 'allow_partial_search_results',
    ];

    public function __construct(
        private readonly EsClientInterface $client,
        private readonly CapabilitiesInterface $capabilities,
    ) {
    }

    /**
     * 首次迭代时才打开 PIT。提前跳出循环且仍持有生成器变量时，请 unset 以立即释放。
     * strict 在打开 PIT 前检查请求依赖，第一页取精确总数，此后逐页核对。
     *
     * @return Generator<int, array<string, mixed>> 原始 hit，含 _source、sort 等返回字段。
     */
    public function iterate(
        string $index,
        array $body = [],
        int $pageSize = 500,
        string $keepAlive = '1m',
        bool $strict = false,
    ): Generator {
        WriteGuard::target($index);
        if ($pageSize < 1 || !preg_match('/^[1-9][0-9]*(?:d|h|m|s|ms|micros|nanos)$/D', $keepAlive)) {
            throw new InvalidArgumentException('PIT requires a positive pageSize and a positive keepAlive duration.');
        }
        foreach ($body as $key => $_) {
            if (!is_string($key) || in_array($key, self::CONFLICTS, true)) {
                throw new InvalidArgumentException("Invalid PIT search body parameter [{$key}].");
            }
        }
        if ($strict) {
            $body = ExportGuard::fixedBody($index, $body);
        }
        foreach (['query', 'post_filter'] as $key) {
            QueryValidator::assertQueryBooleans($body[$key] ?? null, "PIT {$key}");
        }
        $body['sort'] = self::sort(array_key_exists('sort', $body) ? $body['sort'] : []);
        $body['size'] = $pageSize;
        $body['track_total_hits'] = $strict ? true : ($body['track_total_hits'] ?? false);

        $client = $this->client;
        if (!$client instanceof PointInTimeClientInterface) {
            throw new LogicException('PIT iteration requires a client implementing PointInTimeClientInterface.');
        }
        $this->capabilities->assertSupports(EsFeature::POINT_IN_TIME);
        $opened = $client->openPointInTime(['index' => $index, 'keep_alive' => $keepAlive]);
        $id = self::id($opened['id'] ?? null);
        $finished = false;
        $remaining = null;
        try {
            ResponseGuard::assertComplete($opened);
            do {
                $body['pit'] = ['id' => $id, 'keep_alive' => $keepAlive];
                // index、routing 和 preference 由 PIT 继承，搜索请求不能再次指定。
                $response = $client->search(['body' => $body, 'allow_partial_search_results' => false]);
                if (array_key_exists('pit_id', $response)) {
                    $id = self::id($response['pit_id']);
                }
                ResponseGuard::assertComplete($response);
                $hits = self::validatedHits($response, $body, $strict);
                if ($strict) {
                    $remaining ??= ResponseGuard::exactTotal($response, 'Strict PIT');
                    if (count($hits) !== min($remaining, $pageSize)) {
                        throw new UnexpectedValueException('Strict PIT page does not match the remaining hit count.');
                    }
                    $remaining -= count($hits);
                    $body['track_total_hits'] = false;
                }
                if (!$hits) {
                    break;
                }
                $body['search_after'] = $hits[array_key_last($hits)]['sort'];
                foreach ($hits as $hit) {
                    yield $hit;
                }
            } while ($remaining !== 0 && count($hits) === $pageSize);
            $finished = true;
        } finally {
            try {
                $closed = $client->closePointInTime(['body' => ['id' => $id]]);
                if (($closed['succeeded'] ?? null) !== true) {
                    throw new RuntimeException('Elasticsearch failed to close the PIT.');
                }
            } catch (Throwable $error) {
                // 正常读完时报告关闭错误。异常退出或销毁生成器时不能覆盖原始异常。
                if ($finished) {
                    throw $error;
                }
            }
        }
    }

    private static function id(mixed $id): string
    {
        if (!is_string($id) || trim($id) === '') {
            throw new UnexpectedValueException('Elasticsearch returned an invalid PIT ID.');
        }
        return $id;
    }

    /** 先校验整页，避免不完整或重复的游标导致输出重复、漏读或无限循环。 */
    private static function validatedHits(array $response, array $body, bool $strict): array
    {
        $hits = $response['hits']['hits'] ?? null;
        if (!is_array($hits) || !array_is_list($hits) || count($hits) > $body['size']) {
            throw new UnexpectedValueException('Invalid PIT search hits.');
        }
        $after = $body['search_after'] ?? null;
        $previous = null;
        $order = $strict ? self::shardDocOrder($body['sort']) : null;
        foreach ($hits as $hit) {
            $sort = is_array($hit) ? ($hit['sort'] ?? null) : null;
            if (!is_array($sort) || !array_is_list($sort) || count($sort) !== count($body['sort'])
                || $sort === $after || $sort === $previous) {
                throw new UnexpectedValueException('Missing, malformed or repeated PIT sort values.');
            }
            if ($strict && (!is_string($hit['_id'] ?? null) || $hit['_id'] === '')) {
                throw new UnexpectedValueException('Strict PIT requires a document ID for every hit.');
            }
            SearchAfterPaginator::cursor($sort);
            if ($order !== null) {
                self::assertShardDocOrder($sort[0], $previous[0] ?? $after[0] ?? null, $order);
            }
            $previous = $sort;
        }
        return $hits;
    }

    /** 只有单独按 _shard_doc 排序时，才可直接比较相邻命中及跨页边界。 */
    private static function shardDocOrder(array $sort): ?string
    {
        if ($sort === ['_shard_doc']) {
            return 'asc';
        }
        if (count($sort) !== 1 || !isset($sort[0]['_shard_doc'])) {
            return null;
        }
        $options = $sort[0]['_shard_doc'];
        $order = is_string($options) ? $options : (((array) $options)['order'] ?? 'asc');
        $order = is_string($order) ? strtolower($order) : null;
        return in_array($order, ['asc', 'desc'], true) ? $order : null;
    }

    private static function assertShardDocOrder(mixed $value, int|string|null $previous, string $order): void
    {
        if (!(is_int($value) && $value >= 0) && !(is_string($value) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $value))) {
            throw new UnexpectedValueException('Strict PIT requires a non-negative integer _shard_doc.');
        }
        if ($previous === null) {
            return;
        }
        // JSON_BIGINT_AS_STRING 可能返回十进制字符串。避免转为浮点后合并相邻的大整数。
        if (is_int($value) && is_int($previous)) {
            $comparison = $value <=> $previous;
        } else {
            $value = (string) $value;
            $previous = (string) $previous;
            $comparison = (strlen($value) <=> strlen($previous)) ?: strcmp($value, $previous);
        }
        if ($order === 'asc' ? $comparison <= 0 : $comparison >= 0) {
            throw new UnexpectedValueException('Strict PIT _shard_doc values are out of order.');
        }
    }

    /** 显式追加唯一的分片内文档序号，业务排序相同时也有稳定游标。 */
    private static function sort(mixed $sort): array
    {
        if (!is_array($sort) || !array_is_list($sort)) {
            $sort = [$sort];
        }
        $result = [];
        $hasShardDoc = false;
        foreach ($sort as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $result[] = $entry;
                $hasShardDoc = $hasShardDoc || $entry === '_shard_doc';
            } elseif (is_array($entry) && !array_is_list($entry)) {
                foreach ($entry as $field => $options) {
                    $result[] = [$field => $options];
                    $hasShardDoc = $hasShardDoc || $field === '_shard_doc';
                }
            } else {
                throw new InvalidArgumentException('PIT sort expects field names or sort objects.');
            }
        }
        if (!$hasShardDoc) {
            $result[] = ['_shard_doc' => 'asc'];
        }
        return $result;
    }
}
