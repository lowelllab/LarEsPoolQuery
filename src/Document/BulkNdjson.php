<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use InvalidArgumentException;
use Throwable;

/** @internal 只在启用 Bulk 字节上限时计量单个操作，包含每行末尾的 LF。 */
final class BulkNdjson
{
    // 与 SDK 7 的 SmartSerializer 及 SDK 8/9 的 NDJsonSerializer 保持一致。
    private const FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * 保留动作数组供响应校验和监控使用。SDK 原样发送字符串行，正文只编码一次，
     * 避免重复调用 JsonSerializable 或读取下一项时对象变化影响已计量的字节数。
     *
     * @param array{0:array,1?:array} $lines
     * @return array{array{0:array,1?:string}, int} 请求行与未压缩的字节数
     */
    public static function prepare(array $lines): array
    {
        try {
            $bytes = strlen(json_encode($lines[0], self::FLAGS)) + 1;
            if (!isset($lines[1])) {
                return [[$lines[0]], $bytes];
            }
            $source = json_encode($lines[1], self::FLAGS);
            return [[$lines[0], $source], $bytes + strlen($source) + 1];
        } catch (Throwable $e) {
            // JsonSerializable 回调也可能抛错，统一由调用方补充输入位置。
            throw new InvalidArgumentException('Could not encode bulk operation as NDJSON.', 0, $e);
        }
    }
}
