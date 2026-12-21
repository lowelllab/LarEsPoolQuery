<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Observability;

use RuntimeException;

/** 总预算不足以发出下一次 HTTP 请求。已经返回的写入结果不会被改写成超时。 */
final class RequestTimeoutException extends RuntimeException
{
}
