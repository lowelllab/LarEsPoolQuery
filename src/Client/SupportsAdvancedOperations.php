<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Client;

/** @internal 三代 SDK 共用的 Scroll、PIT 和 SQL 端点。 */
trait SupportsAdvancedOperations
{
    public function scroll(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('scroll', self::scrollParams($params)));
    }

    public function clearScroll(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->requireResponse($this->client->clearScroll(self::scrollParams($params))));
    }

    /** SDK 会将顶层 scroll_id 拼入 URL。长游标应放在请求体内，避免超出 URI 长度限制。 */
    private static function scrollParams(array $params): array
    {
        if (isset($params['scroll_id']) && !isset($params['body'])) {
            $params['body'] = ['scroll_id' => $params['scroll_id']];
            unset($params['scroll_id']);
        }
        return $params;
    }

    public function openPointInTime(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('openPointInTime', $params));
    }

    public function closePointInTime(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->requireResponse($this->client->closePointInTime($params)));
    }

    public function sqlQuery(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->sendOnce('query', $params, 'sql'));
    }

    public function sqlClearCursor(array $params): array
    {
        return $this->execute(__FUNCTION__, fn () => $this->requireResponse($this->client->sql()->clearCursor($params)));
    }
}
