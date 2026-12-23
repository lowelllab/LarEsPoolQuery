<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/** @internal 每个窗口持有独立快照。自定义回调仍负责原始 ID 的存储、隔离和顺序。 */
final class ScrollPaginator
{
    private const SESSION = 'es_scroll_contexts';

    public function __construct(
        private readonly EsClientInterface $client,
        private readonly string $scope = '',
    ) {
    }

    public function fetch(
        int $page,
        array $params,
        array $aliases,
        ?callable $store,
        callable $processResults,
        ?PaginationContext $pagination = null,
    ): ResultPaginator {
        $ttl = self::duration($params['scroll']);
        $id = null;
        $token = null;
        $context = [];
        if ($store === null) {
            self::requireSession();
            $key = hash('sha256', json_encode([$params, $aliases], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            [$token, $context] = $this->resume($page, $key);
            $id = $context['id'] ?? null;
        } elseif ($page > 1) {
            $id = $store();
            if (!is_string($id) || trim($id) === '') {
                throw new RuntimeException('Scroll ID not found. Restart from page 1.');
            }
        }

        try {
            $response = $page === 1
                ? $this->client->search($params)
                : $this->client->scroll(['scroll_id' => $id, 'scroll' => $params['scroll']]);

            // 即便响应不完整，清理也要使用 ES 最后返回的 ID。
            $next = $response['_scroll_id'] ?? null;
            if (!is_string($next) || trim($next) === '') {
                throw new UnexpectedValueException('Missing Elasticsearch scroll ID.');
            }
            $id = $next;
            ResponseGuard::assertComplete($response);
            $size = $params['size'];
            $total = self::validatedTotal($response, $page, $size);
            if (isset($context['total']) && $context['total'] !== $total) {
                throw new UnexpectedValueException('Elasticsearch scroll snapshot total changed.');
            }

            $pagination ??= PaginationContext::resolve(null);
            $result = new ResultPaginator($processResults($response), $total, $size, $page, $pagination->options());
            if ($store !== null) {
                $store($id);
            }
            if ($result->hasMorePages()) {
                if ($store === null) {
                    $context['page'] = $page;
                    $context['id'] = $id;
                    $context['total'] = $total;
                    $context['expires'] = now()->getTimestampMs() + $ttl;
                    $this->remember($token, $context);
                    $result->scroll_token = $token;
                }
                $id = null; // 下一页接管上下文。
            }
            return $result->forwardOnly($result->scroll_token === null ? [] : ['scroll_token' => $result->scroll_token]);
        } finally {
            if ($id !== null) {
                $this->clear($id);
            }
        }
    }

    /** Scroll 返回的是快照内精确总数，不能逐页用实时 _count 替换。 */
    private static function validatedTotal(array $response, int $page, int $size): int
    {
        $total = $response['hits']['total'] ?? null;
        if (is_array($total) && (!array_key_exists('relation', $total) || $total['relation'] === 'eq')) {
            $total = $total['value'] ?? null;
        }
        $hits = $response['hits']['hits'] ?? null;
        $offset = ($page - 1) * $size;
        if (!is_int($total) || $total < 0 || !is_array($hits) || !array_is_list($hits)
            || ($page > 1 && $offset >= $total) || count($hits) !== min($size, $total - $offset)) {
            throw new UnexpectedValueException('Incomplete Elasticsearch scroll page or invalid total.');
        }
        foreach ($hits as $hit) {
            $id = is_array($hit) ? ($hit['_id'] ?? null) : null;
            if (!is_int($id) && (!is_string($id) || $id === '')) {
                throw new UnexpectedValueException('Invalid Elasticsearch scroll hit.');
            }
        }
        return $total;
    }

    private static function duration(string $scroll): float
    {
        if (!preg_match('/^([1-9][0-9]*)(d|h|m|s|ms|micros|nanos)$/D', $scroll, $parts)) {
            throw new InvalidArgumentException('Scroll requires a positive keep-alive duration.');
        }
        return (float) $parts[1] * [
            'd' => 86400000, 'h' => 3600000, 'm' => 60000, 's' => 1000,
            'ms' => 1, 'micros' => 0.001, 'nanos' => 0.000001,
        ][$parts[2]];
    }

    private static function requireSession(): void
    {
        $app = Facade::getFacadeApplication();
        if (!$app?->bound('request') || !$app->bound('session') || !function_exists('request') || !function_exists('session')) {
            throw new InvalidArgumentException('Scroll tokens require Laravel request and session services. Use custom Scroll ID storage or pitIterator().');
        }
    }

    private function owner(): string
    {
        $user = request()->user();
        return hash('sha256', serialize([
            $this->scope, session()->getId(), get_debug_type($user), $user?->getAuthIdentifier(),
        ]));
    }

    /** @return array{string, array} */
    private function resume(int $page, string $key): array
    {
        $token = request()->input('scroll_token');
        $owner = $this->owner();
        if ($page === 1) {
            if (request()->has('scroll_token')) {
                throw new InvalidArgumentException('Remove scroll_token to start a new scroll.');
            }
            return ['esqb_' . bin2hex(random_bytes(16)), ['owner' => $owner, 'key' => $key]];
        }

        $matching = array_filter(self::active(), static fn ($ctx) => $ctx['owner'] === $owner && $ctx['key'] === $key);
        // 兼容仅发送 page 的旧客户端。多窗口有歧义时，必须带上对应链接的令牌。
        if (!request()->has('scroll_token') && count($matching) === 1 && empty(reset($matching)['explicit'])) {
            $token = array_key_first($matching);
        }
        if (!is_string($token) || !isset($matching[$token])) {
            throw new RuntimeException('Missing, expired or mismatched scroll_token. Restart from page 1.', 400);
        }
        $context = $matching[$token];
        if ($context['page'] + 1 !== $page) {
            throw new RuntimeException('Scroll pagination is sequential only. Use the next page link.', 400);
        }
        // 请求一旦发出，即使响应丢失也不能再用旧 ID 重试。
        session()->forget(self::SESSION . '.' . $token);
        return [$token, $context];
    }

    private static function active(): array
    {
        $now = now()->getTimestampMs();
        $all = session()->get(self::SESSION, []);
        $active = array_filter($all, static fn ($ctx) => $ctx['expires'] > $now);
        if (count($active) !== count($all)) {
            session()->put(self::SESSION, $active);
        }
        return $active;
    }

    private function remember(string $token, array $context): void
    {
        $active = self::active();
        foreach ($active as $other => $existing) {
            if ($existing['owner'] === $context['owner'] && $existing['key'] === $context['key']) {
                $context['explicit'] = $active[$other]['explicit'] = true;
            }
        }
        $active[$token] = $context;
        session()->put(self::SESSION, $active);
    }

    public function clearToken(string $token): bool
    {
        self::requireSession();
        $context = self::active()[$token] ?? null;
        if (!$context || $context['owner'] !== $this->owner()) {
            return false;
        }
        session()->forget(self::SESSION . '.' . $token);
        return $this->clear($context['id']);
    }

    public function clear($scrollId): bool
    {
        try {
            $response = $this->client->clearScroll(['scroll_id' => $scrollId]);
            return ($response['succeeded'] ?? true) === true;
        } catch (Throwable) {
            // 清理失败不能覆盖原始异常，ES 也会按 keep-alive 回收。
            return false;
        }
    }
}
