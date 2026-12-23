<?php

namespace Lowell\EsQueryBuilder\Pagination;

use Generator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use Lowell\EsQueryBuilder\Advanced\ResponseGuard;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/** @internal Laravel 分页入口，沿用构建器的计数、请求和结果整形钩子。 */
trait PaginatesQueries
{
    private const AUTO_SCROLL_THRESHOLD = 200000;

    protected $offset = 0;
    protected $limit = 0;
    protected $searchAfter = null;
    private bool $cursorPage = false;

    /**
     * 在同一快照内遍历命中记录。保留条件、排序和字段别名，take() 限制总行数。
     * PIT 管理自己的游标，且每次打开独立的快照，不读取普通分页缓存。
     * strict 仅接受可检查的固定请求输入，并在遍历时核对原始命中总数。
     *
     * @return Generator<int, array>
     */
    public function pitIterator(int $pageSize = 500, string $keepAlive = '1m', bool $strict = false): Generator
    {
        return (clone $this)->iterateSnapshot($pageSize, $keepAlive, $strict);
    }

    private function iterateSnapshot(int $pageSize, string $keepAlive, bool $strict): Generator
    {
        if ($this->offset !== 0 || $this->limit < 0 || !empty($this->searchAfter)
            || $this->preference !== null || $this->aggregations !== []) {
            throw new InvalidArgumentException('PIT does not accept skip, negative take, search_after, preference or aggregations.');
        }
        // 保留子类 buildParams() 注入的过滤条件。不可移植的请求参数必须拒绝，不能悄悄丢掉。
        $params = $this->preparedParams();
        if (array_diff(array_keys($params), ['index', 'body', 'size', 'from'])
            || ($params['from'] ?? 0) !== 0 || (isset($params['size']) && $params['size'] !== $this->getLimit())) {
            throw new InvalidArgumentException('PIT cannot safely apply custom request parameters or routing.');
        }
        $body = $params['body'];
        $limit = $this->getLimit();
        $pit = new PointInTime($this->client, $this->capabilities());
        $size = min($pageSize, $this->maxResultWindow(), $limit ?: PHP_INT_MAX);
        $delivered = 0;
        foreach ($pit->iterate($params['index'], $body, $size, $keepAlive, $strict) as $hit) {
            if (!isset($hit['_id'])) {
                throw new UnexpectedValueException('Missing PIT document ID.');
            }
            $rows = $this->processResults(['hits' => ['hits' => [$hit]]]);
            if ($rows->isEmpty()) {
                continue;
            }
            $row = $rows->first();
            if ($rows->count() !== 1 || !is_array($row) || (isset($row['_id']) && $row['_id'] !== $hit['_id'])) {
                throw new UnexpectedValueException('PIT processResults must return at most one row per hit.');
            }
            if ($strict && (($row['_id'] ?? null) !== $hit['_id'] || ($row['_sort'] ?? null) !== $hit['sort'])) {
                throw new UnexpectedValueException('Strict PIT processResults must preserve _id and _sort.');
            }
            if ($this->includeIndex && ($row['_index'] ?? null) !== self::hitIndex($hit)) {
                throw new UnexpectedValueException('PIT processResults must preserve _index.');
            }
            yield $row;
            if ($limit > 0 && ++$delivered >= $limit) {
                return;
            }
        }
    }

    /**
     * 跳过指定数量的记录
     */
    public function skip(int $value)
    {
        if ($value < 0) {
            throw new InvalidArgumentException('skip() must be non-negative.');
        }
        $this->offset = $value;
        return $this;
    }

    /**
     * 获取指定数量的记录
     */
    public function take(int $value)
    {
        if ($value < 0) {
            throw new InvalidArgumentException('take() must be non-negative.');
        }
        $this->limit = $value;
        return $this;
    }

    public function getLimit(): int
    {
        return (int) $this->limit;
    }

    public function maxResultWindow(): int
    {
        return SearchAfterPaginator::positiveInt($this->config['max_result_window'], 'max_result_window');
    }

    /** get() 的 take 是请求大小。PIT 的 take 则是可跨多页的总条数。 */
    private function assertResultWindow(): void
    {
        if (($this->limit ?: 10) > $this->maxResultWindow() - $this->offset) {
            throw new InvalidArgumentException('Requested window exceeds max_result_window; use search_after or PIT.');
        }
    }

    /**
     * 设置 search_after 分页的排序值
     * @param array $searchAfter
     * @return $this
     */
    public function searchAfter(array $searchAfter)
    {
        $this->searchAfter = SearchAfterPaginator::cursor($searchAfter);
        return $this;
    }

    /**
     * 清除 search_after 游标，使下次查询回到首页
     * @return $this
     */
    public function clearSearchAfter()
    {
        $this->searchAfter = null;
        return $this;
    }

    public function getLastSortValue(Collection $page)
    {
        return SearchAfterPaginator::lastSort($page);
    }

    /** @return LengthAwarePaginator */
    public function autoPaginate(int $perPage = 15)
    {
        $context = PaginationContext::resolve($this->config['pagination_context'] ?? null);
        $size = SearchAfterPaginator::positiveInt($context->input('pageSize', $perPage), 'pageSize');
        if ($context->has('scroll_token')) {
            if ($this->searchAfter !== null || $context->has('last_sort')) {
                throw new InvalidArgumentException('scroll_token and search_after cannot be combined.');
            }
            return $this->scrollPaginate($size);
        }
        return (clone $this)->paginateRequest($size, null, ['*'], true);
    }

    public function paginate(int $perPage = 15, $page = null, $columns = ['*'])
    {
        return (clone $this)->paginateRequest($perPage, $page, $columns, false);
    }

    /** 页码分页只执行一次搜索，在窗口内多取一条判断是否还有下一页，不读写普通分页缓存。 */
    public function simplePaginate(int $perPage = 15, $page = null, $columns = ['*']): Paginator
    {
        $context = PaginationContext::resolve($this->config['pagination_context'] ?? null);
        $page = SearchAfterPaginator::positiveInt($page ?? $context->input('page', 1), 'page');
        if ($this->searchAfter !== null || $context->has('last_sort') || $context->has('scroll_token')) {
            throw new InvalidArgumentException('simplePaginate does not accept search_after or Scroll cursors.');
        }
        $query = clone $this;
        if ($columns !== ['*']) {
            $query->select($columns);
        }
        [$size, $maxPage] = $this->pageWindow($page, $perPage, false);
        if ($size === 0) {
            return new SimpleResultPaginator(new Collection(), $perPage, $page, $context, $maxPage);
        }
        try {
            $query->skip(($page - 1) * $perPage)->take($size + (int) ($page < $maxPage));
            $params = $query->checkedParams();
            $query->assertOffsetParams($params);
            unset($params['track_total_hits']);
            $params['body']['track_total_hits'] = false;
            $params = $query->finalizeParams($params);
            $query->logQuery($params);
            $response = $query->searchResponse($params);
            // 预读记录属于下一页。先按原始命中截断，避免子类过滤记录后重复交付预读行。
            $more = $page < $maxPage && count($response['hits']['hits']) > $perPage;
            if ($more) {
                $response['hits']['hits'] = array_slice($response['hits']['hits'], 0, $perPage);
            }
            $items = $query->processResults($response);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($this->config['throw_exceptions'] || $e instanceof \UnexpectedValueException) {
                throw new RuntimeException("ES Simple Paginate failed: {$e->getMessage()}", 500, $e);
            }
            $this->queryFailure('query.paginate', $e);
            return new SimpleResultPaginator(new Collection(), $perPage, $page, $context, $maxPage);
        }
        return (new SimpleResultPaginator($items, $perPage, $page, $context, $maxPage))->hasMorePagesWhen($more);
    }

    /** @return array{int, ?int} */
    private function pageWindow(int $page, int $perPage, bool $cursor): array
    {
        $window = SearchAfterPaginator::window(
            $page, $perPage, $cursor, $this->maxResultWindow(), $this->config['throw_exceptions'],
        );
        if ($window[0] !== $perPage) {
            $this->queryLog('warning', 'ES pagination limited by max_result_window');
            Telemetry::forClient($this->client)->signal('query.paginate', 'clamped');
        }
        return $window;
    }

    /** 从第一页启用游标模式，仅提供下一页链接。 */
    public function cursorPaginate(int $perPage = 15, $page = null, $columns = ['*']): LengthAwarePaginator
    {
        return (clone $this)->paginateRequest($perPage, $page, $columns, false, true);
    }

    /** 在副本上设置临时窗口和投影，避免挂起请求在恢复前受到其他分页调用的影响。 */
    private function paginateRequest(
        int $perPage,
        mixed $page,
        mixed $columns,
        bool $automatic,
        bool $cursor = false,
    ): LengthAwarePaginator {
        $context = PaginationContext::resolve($this->config['pagination_context'] ?? null);
        $page = SearchAfterPaginator::positiveInt($page ?? $context->input('page', 1), 'page');
        SearchAfterPaginator::positiveInt($perPage, 'perPage');
        $scroll = false;
        try {
            if ($columns !== ['*']) {
                $this->select($columns);
            }
            if ($context->has('last_sort')) {
                $requested = SearchAfterPaginator::cursor($context->input('last_sort'));
                if ($this->searchAfter !== null && !SearchAfterPaginator::samePosition($this->searchAfter, $requested)) {
                    throw new InvalidArgumentException('Conflicting last_sort and search_after values.');
                }
                $this->searchAfter = $requested;
            }
            if ($cursor && $page > 1 && $this->searchAfter === null) {
                throw new InvalidArgumentException('cursorPaginate requires last_sort after the first page.');
            }
            $this->cursorPage = $cursor || $this->searchAfter !== null;
            // 仅非游标首页允许选择 Scroll。选型依据与分页结果属于同一次缓存快照。
            $chooseMode = $automatic && $page === 1 && !$this->cursorPage;
            [$size, $maxPage] = $this->pageWindow($page, $perPage, $this->cursorPage);
            if ($size === 0) {
                // 只需要总数。保持请求页码，不回退到最后一页或重用该页的缓存。
                return SearchAfterPaginator::make(
                    new Collection(), $this->queryTotal(), $perPage, $page, null,
                    context: $context, maxPage: $maxPage,
                );
            }
            if ($this->cursorPage) {
                $perPage = $size;
            }
            $this->take($size);

            $data = $this->pageData(
                $page,
                $perPage,
                fn (array $params, ?array $count) => $this->fetchPage(
                    $params, $count, $perPage, $maxPage !== null && $page < $maxPage, $chooseMode,
                ),
            );
            // 普通 paginate() 预热的首页也可能超过阈值。绝不缓存会话令牌或把探测页交给处理器两次。
            if ($data === null || ($chooseMode && $data[1] > self::AUTO_SCROLL_THRESHOLD)) {
                $scroll = true;
                return $this->scrollPaginate($perPage);
            }
            [$items, $total, $more, $lastSort] = $data;
            if (!$this->cursorPage) {
                $lastSort = $this->getLastSortValue($items);
            }
            return SearchAfterPaginator::make(
                $items, $total, $perPage, $page, $lastSort, $this->cursorPage ? $more : null, $context, $maxPage,
                $this->cursorPage ? null : $more,
            );
        } catch (InvalidArgumentException $e) {
            // 调用方写错了查询，不属于「ES 不可达」的降级范围；吞掉等于又回到静默出错
            throw $e;
        } catch (Throwable $e) {
            if ($scroll || $this->config['throw_exceptions'] || $this->cursorPage || $e instanceof \UnexpectedValueException) {
                throw new RuntimeException("ES Paginate failed: {$e->getMessage()}", 500, $e);
            }
            $this->queryFailure('query.paginate', $e);
            return SearchAfterPaginator::make(
                new Collection(), 0, $perPage, $page, null, context: $context, maxPage: $maxPage ?? null,
            );
        }
    }

    /** @return array{Collection,int,?bool,?array}|null null 表示需要另开 Scroll。 */
    private function fetchPage(
        array $params,
        ?array $count,
        int $perPage,
        bool $withinWindow,
        bool $chooseMode,
    ): ?array {
        $response = null;
        if ($count === null) {
            $this->logQuery($params);
            $response = $this->searchResponse($params);
            $total = ResponseGuard::exactTotal($response, 'paginate()');
            $rows = count($response['hits']['hits']);
            $expected = min($params['size'], max(0, $total - ($params['from'] ?? 0)));
            // 续页的总数仍包含游标之前的命中，无法根据它断言还剩多少条。
            if ($rows > $expected || ($this->searchAfter === null && $rows !== $expected)) {
                throw new UnexpectedValueException('Pagination hit count does not match the requested window.');
            }
        } else {
            $total = $this->queryTotal($count);
        }
        if ($chooseMode && $total > self::AUTO_SCROLL_THRESHOLD) {
            return null;
        }
        if ($response === null) {
            $this->logQuery($params);
        }
        if ($this->cursorPage) {
            $batch = $this->readCursorPage($params, $perPage, $response);
            return [$batch->items, $total, $batch->hasMore, $batch->lastSort];
        }
        $response ??= $this->searchResponse($params);
        $more = null;
        if (isset($params['body']['collapse'])) {
            // 分组总数来自近似统计。按原始命中探测下一页，预读行不交给处理器。
            $more = $withinWindow && count($response['hits']['hits']) > $perPage;
            if ($more) {
                array_pop($response['hits']['hits']);
            }
        }
        return [$this->processResults($response), $total, $more, null];
    }

    /** @return array{search: array, count?: array} */
    private function pageRequests(int $page, int $perPage): array
    {
        $count = $this->checkedParams(true);
        $params = $this->checkedParams();
        if (!$this->cursorPage) {
            $this->assertOffsetParams($params);
            $params['from'] = ($page - 1) * $perPage;
            if (isset($params['body']['collapse'])) {
                [, $maxPage] = SearchAfterPaginator::window(
                    $page, $perPage, false, $this->maxResultWindow(), $this->config['throw_exceptions'],
                );
                if ($page < $maxPage) {
                    ++$params['size'];
                }
            }
        } else {
            if (empty($params['body']['sort'])) {
                throw new InvalidArgumentException('cursorPaginate requires an explicit sort.');
            }
            SearchAfterPaginator::assertCollapseSort($params['body']);
            if (isset($params['scroll']) || isset($params['search_after'])
                || ($params['body']['search_after'] ?? null) !== $this->searchAfter || ($params['from'] ?? 0) !== 0
                || isset($params['body']['from']) || ($params['size'] ?? null) !== $perPage || isset($params['body']['size'])) {
                throw new InvalidArgumentException('Cannot override search_after, from or size during cursor pagination.');
            }
            unset($params['from']);
            $params['size'] = SearchAfterPage::requestSize($perPage, $this->maxResultWindow());
        }
        if (self::samePageScope($params, $count)) {
            unset($params['track_total_hits']);
            $params['body']['track_total_hits'] = true;
            return ['search' => $this->finalizeParams($params)];
        }
        return ['search' => $this->finalizeParams($params), 'count' => $this->prepareCount($count)];
    }

    /** 只有能证明计数与搜索的匹配范围相同，才用同一响应的精确总数。未知扩展保留独立计数。 */
    private static function samePageScope(array $search, array $count): bool
    {
        if (isset($search['body']['collapse']) || isset($count['body']['collapse'])) {
            return false;
        }
        $scope = self::withoutHitOptions($search);
        if (array_diff(array_keys($scope), ['index', 'body', 'routing', 'preference'])
            || array_diff(array_keys($scope['body']), ['query', 'post_filter', 'runtime_mappings', 'min_score'])) {
            return false;
        }
        return $scope === self::withoutHitOptions($count);
    }

    private function assertOffsetParams(array $params): void
    {
        if (($params['from'] ?? 0) !== $this->offset || ($params['size'] ?? 0) !== $this->limit
            || isset($params['scroll']) || isset($params['search_after'])
            || array_intersect(['size', 'from', 'search_after'], array_keys($params['body']))) {
            throw new InvalidArgumentException('Cannot override cursor, from or size during offset pagination.');
        }
    }

    /** @internal SearchAfterIterator 复用游标读取逻辑，不计数也不复用分页结果缓存。 */
    public function readIteratorPage(?array $after): SearchAfterPage
    {
        $query = clone $this;
        if ($after === null) {
            // 首次读取和 rewind 沿用原边界，保留 skip 与 search_after 的互斥校验。
            $after = $query->searchAfter;
        } else {
            $query->skip(0)->searchAfter($after);
        }
        $query->assertResultWindow();
        $params = $query->preparedParams();
        SearchAfterPaginator::assertCollapseSort($params['body']);
        if (isset($params['scroll']) || isset($params['search_after'])
            || empty($params['body']['sort']) || ($params['body']['search_after'] ?? null) !== $after
            || ($params['from'] ?? 0) !== $query->offset || ($params['size'] ?? null) !== $query->limit
            || isset($params['body']['from']) || isset($params['body']['size'])) {
            throw new InvalidArgumentException('Invalid search_after iterator sort or window.');
        }
        return $query->readCursorPage($params, $query->limit);
    }

    private function readCursorPage(array $params, int $perPage, ?array $firstPage = null): SearchAfterPage
    {
        return SearchAfterPage::read(
            $this->searchAfter,
            SearchAfterPaginator::sortWidth($params['body']['sort']),
            $perPage,
            $this->maxResultWindow() - ($params['from'] ?? 0),
            function (?array $after, int $size) use ($params, $firstPage): array {
                if ($firstPage !== null && $after === $this->searchAfter) {
                    return $firstPage;
                }
                $params['size'] = $size;
                if (($params['body']['search_after'] ?? null) !== $after) {
                    unset($params['from']);
                    $params['body']['search_after'] = $after;
                    if ($firstPage !== null) {
                        $params['body']['track_total_hits'] = false;
                    }
                    $params = $this->finalizeParams($params);
                }
                return $this->searchResponse($params);
            },
            $this->processResults(...),
            $this->config['cursor_max_requests'],
            $this->includeIndex,
        );
    }

    /** 默认使用 session 中独立的滚动快照，后续请求请沿用 nextPageUrl()。 */
    public function scrollPaginate(int $perPage = 15, string $scroll = '1m', $storeScrollIdCallback = null)
    {
        // 搜索期间其他 Fiber 可能更改字段投影，结果处理器必须绑定到发起请求时的副本。
        return (clone $this)->scrollRequest($perPage, $scroll, $storeScrollIdCallback);
    }

    private function scrollRequest(int $perPage, string $scroll, $storeScrollIdCallback)
    {
        $context = PaginationContext::resolve($this->config['pagination_context'] ?? null);
        $page = SearchAfterPaginator::positiveInt($context->input('page', 1), 'page');
        if ($perPage < 1 || $perPage > $this->maxResultWindow()) {
            throw new InvalidArgumentException('Scroll requires a positive perPage within max_result_window.');
        }
        if ($storeScrollIdCallback !== null && !is_callable($storeScrollIdCallback)) {
            throw new InvalidArgumentException('Scroll ID storage must be callable.');
        }
        if ($storeScrollIdCallback === null && isset($this->config['pagination_context'])) {
            throw new InvalidArgumentException('An explicit pagination_context requires custom Scroll ID storage or pitIterator().');
        }

        try {
            $params = $this->checkedParams();
            if (($params['from'] ?? 0) !== 0 || ($params['body']['from'] ?? 0) !== 0
                || array_intersect(['pit', 'search_after', 'collapse', 'slice'], array_keys($params['body']))) {
                throw new InvalidArgumentException('Scroll cannot be combined with skip, PIT, search_after, collapse or slice.');
            }
            unset($params['from'], $params['body']['from'], $params['body']['size'], $params['track_total_hits']);
            $params['size'] = $perPage;
            $params['scroll'] = $scroll;
            $params['body']['track_total_hits'] = true;
            $params = $this->finalizeParams($params);
            if ($page === 1) {
                $this->logQuery($params);
            }
            return (new ScrollPaginator($this->client, $this->cacheScopeKey()))->fetch(
                $page, $params, $this->projectionIdentity($params), $storeScrollIdCallback, $this->processResults(...), $context,
            );
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable $e) {
            // 已开始的遍历或不完整的响应不能降级为空页，否则调用方会静默丢失数据。
            if ($page > 1 || $e instanceof \UnexpectedValueException || $this->config['throw_exceptions']) {
                throw new RuntimeException('ES Scroll Paginate failed: ' . $e->getMessage(), 500, $e);
            }
            $this->queryFailure('query.scroll', $e);
            return new LengthAwarePaginator([], 0, $perPage, $page, $context->options());
        }
    }

    /** 支持默认存储返回的 scroll_token 及自定义存储持有的原始 Scroll ID。 */
    public function clearScroll($scrollId)
    {
        $paginator = new ScrollPaginator($this->client, $this->cacheScopeKey());
        if (is_string($scrollId) && str_starts_with($scrollId, 'esqb_')) {
            return $paginator->clearToken($scrollId);
        }
        return $paginator->clear($scrollId);
    }
}
