<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Observability;

use InvalidArgumentException;
use Psr\Http\Client\NetworkExceptionInterface;
use Throwable;
use UnexpectedValueException;

/** 只检查状态码、传输错误码和异常类型，不分析或记录可能包含请求内容的错误文本。 */
final class FailureClassifier
{
    public static function http(int $status): string
    {
        return match ($status) {
            401 => 'authentication',
            403 => 'authorization',
            404 => 'not_found',
            408, 504 => 'timeout',
            409 => 'conflict',
            429 => 'rate_limited',
            default => $status >= 500 ? 'server' : 'request',
        };
    }

    public static function classify(Throwable $error, ?int $errno = null): string
    {
        $connection = false;
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            $number = $errno;
            if ($cause instanceof \GuzzleHttp\Exception\RequestException || $cause instanceof \GuzzleHttp\Exception\ConnectException) {
                $number ??= $cause->getHandlerContext()['errno'] ?? null;
            }
            if ($cause instanceof RequestTimeoutException || $number === 28
                || str_ends_with($cause::class, '\\Curl\\OperationTimeoutException')) {
                return 'timeout';
            }
            if (in_array($number, [35, 51, 58, 60, 77, 83, 90, 91], true)) {
                return 'tls';
            }
            $code = (int) $cause->getCode();
            if ($code >= 400 && $code <= 599) {
                return self::http($code);
            }
            if ($number || $cause instanceof NetworkExceptionInterface
                || str_ends_with($cause::class, '\\Curl\\CouldNotConnectToHost')
                || str_ends_with($cause::class, '\\Curl\\CouldNotResolveHostException')
                || str_ends_with($cause::class, '\\NoNodesAvailableException')
                || str_ends_with($cause::class, '\\NoNodeAvailableException')
                || str_ends_with($cause::class, '\\ConnectException')) {
                // SDK 耗尽重试时可能包装了更具体的超时、证书或 HTTP 错误。
                $connection = true;
            }
        }
        return match (true) {
            $connection => 'connection',
            $error instanceof InvalidArgumentException => 'validation',
            $error instanceof UnexpectedValueException, $error instanceof \JsonException => 'invalid_response',
            default => 'unknown',
        };
    }
}
