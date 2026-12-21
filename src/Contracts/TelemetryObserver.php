<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Contracts;

/** 可选 Laravel 绑定。同步接收请求、缓存或降级事件，建议在回调内只做轻量计数。 */
interface TelemetryObserver
{
    public function __invoke(array $event): void;
}
