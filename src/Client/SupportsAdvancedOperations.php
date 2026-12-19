<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Client;

/** @internal 三代 SDK 共用的 PIT 和 SQL 端点。 */
trait SupportsAdvancedOperations
{
    public function openPointInTime(array $params): array
    {
        return $this->requireResponse($this->client->openPointInTime($params));
    }

    public function closePointInTime(array $params): array
    {
        return $this->requireResponse($this->client->closePointInTime($params));
    }

    public function sqlQuery(array $params): array
    {
        return $this->requireResponse($this->client->sql()->query($params));
    }

    public function sqlClearCursor(array $params): array
    {
        return $this->requireResponse($this->client->sql()->clearCursor($params));
    }
}
