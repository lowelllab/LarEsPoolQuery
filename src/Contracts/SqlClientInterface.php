<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Contracts;

interface SqlClientInterface
{
    public function sqlQuery(array $params): array;

    public function sqlClearCursor(array $params): array;
}
