<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Advanced;

use BackedEnum;
use InvalidArgumentException;
use JsonSerializable;
use Lowell\EsQueryBuilder\Cache\QueryDependencies;
use stdClass;
use UnexpectedValueException;

/** @internal PIT 固定目标索引，严格模式还需固定发送给 ES 的查询输入。 */
final class ExportGuard
{
    // 只允许已检查的查询、排序及静态输出选项。新功能需先审查其外部依赖。
    private const OPTIONS = [
        'query', 'post_filter', 'sort', '_source', 'stored_fields', 'fields', 'docvalue_fields',
        'version', 'seq_no_primary_term', 'track_scores', 'track_total_hits', 'min_score', 'timeout',
    ];

    public static function fixedBody(string $index, array $body): array
    {
        if (array_diff(array_keys($body), self::OPTIONS)) {
            throw new InvalidArgumentException('Strict PIT requires a static search body without scripts or unsupported options.');
        }
        // 在首个请求前断开可变引用。保留空对象与空列表的区别，不调用自定义序列化器。
        $body = self::copy($body);
        $dependencies = QueryDependencies::analyze([['index' => $index, 'body' => $body]], strict: true);
        if ($dependencies['indices']) {
            throw new InvalidArgumentException('Strict PIT cannot freeze a terms lookup. Supply fixed values.');
        }
        if ($dependencies['bypass'] === 'relative_time') {
            throw new InvalidArgumentException('Strict PIT requires an absolute date instead of a relative time.');
        }
        if ($dependencies['bypass'] !== null) {
            throw new InvalidArgumentException('Strict PIT cannot verify a dynamic query or sort.');
        }
        return $body;
    }

    private static function copy(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 512) {
            throw new InvalidArgumentException('Excessive nesting in strict PIT input.');
        }
        if (is_array($value) || (is_object($value) && $value::class === stdClass::class)) {
            $result = [];
            foreach ($value as $key => $child) {
                $result[$key] = self::copy($child, $depth + 1);
            }
            return is_array($value) ? $result : (object) $result;
        }
        if ($value instanceof BackedEnum && !$value instanceof JsonSerializable) {
            return $value->value;
        }
        if (($value !== null && !is_scalar($value)) || (is_float($value) && !is_finite($value))) {
            throw new InvalidArgumentException('Strict PIT requires fixed JSON values.');
        }
        return $value;
    }

    public static function exactTotal(array $response): int
    {
        $total = $response['hits']['total'] ?? null;
        if (is_array($total) && ($total['relation'] ?? null) === 'eq') {
            $total = $total['value'] ?? null;
        }
        if (!is_int($total) || $total < 0) {
            throw new UnexpectedValueException('Strict PIT requires an exact total hit count.');
        }
        return $total;
    }
}
