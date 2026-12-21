<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use RuntimeException;
use Throwable;

/** ES 返回了超时、部分失败或不完整的同步操作结果。 */
final class ByQueryException extends RuntimeException
{
    public function __construct(public readonly array $response, int $status = 0, ?Throwable $previous = null)
    {
        parent::__construct(
            'Elasticsearch by-query operation incomplete. Inspect the response before retrying.',
            $status,
            $previous,
        );
    }
}
