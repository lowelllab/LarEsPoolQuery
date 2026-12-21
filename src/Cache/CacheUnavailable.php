<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use RuntimeException;

/** @internal 仅由缓存读、锁获取和版本查询抛出。与 ES 执行失败分开处理。 */
final class CacheUnavailable extends RuntimeException
{
}
