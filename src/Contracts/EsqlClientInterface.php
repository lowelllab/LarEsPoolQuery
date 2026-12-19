<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Contracts;

interface EsqlClientInterface
{
    public function esqlQuery(array $params): array;
}
