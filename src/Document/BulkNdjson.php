<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use InvalidArgumentException;
use ReflectionReference;
use Throwable;

/** @internal 入批时固定正文。启用字节上限时另计量每行及末尾的 LF。 */
final class BulkNdjson
{
    // 与 SDK 7 的 SmartSerializer 及 SDK 8/9 的 NDJsonSerializer 保持一致。
    private const FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * 默认给自定义客户端的正文仍为数组。纯值数组依赖 PHP 的写时复制，无需额外编码。
     * 含可变值时按整行取快照，保证递归检测、深度和 jsonSerialize() 调用与字节限制模式一致。
     */
    public static function snapshot(array $source): array
    {
        if (self::plain($source)) {
            return $source;
        }
        try {
            // 解码深度比编码多一层，保留空对象和数字键对象。
            $copy = json_decode(json_encode($source, self::FLAGS), false, 513, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Could not encode bulk operation as NDJSON.', 0, $e);
        }
        return self::restoreArrays($source, (array) $copy);
    }

    private static function plain(array $source, int $depth = 512): bool
    {
        if ($depth < 1) {
            return false;
        }
        foreach ($source as $key => $value) {
            if (ReflectionReference::fromArrayElement($source, $key) !== null
                || (is_float($value) && !is_finite($value))
                || (is_array($value) ? !self::plain($value, $depth - 1) : $value !== null && !is_scalar($value))) {
                return false;
            }
        }
        return true;
    }

    /** JSON 对象只在原来是关联数组的位置转回数组，保留 update 的 doc 等数组结构。 */
    private static function restoreArrays(array $source, array $copy): array
    {
        foreach ($copy as $key => $value) {
            if (is_array($source[$key] ?? null) && (is_object($value) || is_array($value))) {
                $copy[$key] = self::restoreArrays($source[$key], (array) $value);
            }
        }
        return $copy;
    }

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
