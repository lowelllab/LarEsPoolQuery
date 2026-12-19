<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Contracts;

interface PointInTimeClientInterface
{
    public function openPointInTime(array $params): array;

    public function closePointInTime(array $params): array;
}
