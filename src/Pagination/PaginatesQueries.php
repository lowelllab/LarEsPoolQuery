<?php

namespace Lowell\EsQueryBuilder\Pagination;

use Generator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Advanced\PointInTime;
use RuntimeException;
use Throwable;

/** @internal Laravel 分页入口，沿用构建器的计数、请求和结果整形钩子。 */
trait PaginatesQueries
{
    protected $offset = 0;
    protected $limit = 0;
    protected $searchAfter = null;

    /**
     * 在同一快照内遍历命中记录。保留条件、排序和字段别名，take() 限制总行数。
     * PIT 管理自己的游标，且每次打开独立的快照，不读取普通分页缓存。
     *
     * @return Generator<int, array>
     */
    public function pitIterator(int $pageSize = 500, string $keepAlive = '1m'): Generator
    {
        return (clone $this)->iterateSnapshot($pageSize, $keepAlive);
    }

    private function iterateSnapshot(int $pageSize, string $keepAlive): Generator
    {
        if ($this->offset !== 0 || $this->limit < 0 || !empty($this->searchAfter)
            || $this->preference !== null || $this->aggregations !== []) {
            throw new InvalidArgumentException('PIT does not accept skip, negative take, search_after, preference or aggregations.');
        }
        // 保留子类 buildParams() 注入的过滤条件。不可移植的请求参数必须拒绝，不能悄悄丢掉。
        $params = $this->preparedParams();
        if (array_diff(array_keys($params), ['index', 'body', '_source', 'size', 'from'])
            || ($params['from'] ?? 0) !== 0 || (isset($params['size']) && $params['size'] !== $this->getLimit())) {
            throw new InvalidArgumentException('PIT cannot safely apply custom request parameters or routing.');
        }
        $body = $params['body'];
        if (array_key_exists('_source', $params)) {
            $body['_source'] = $params['_source'];
        }
        $limit = $this->getLimit();
        $pit = new PointInTime($this->client, $this->capabilities());
        $size = $limit > 0 ? min($pageSize, $limit) : $pageSize;
        foreach ($pit->iterate($params['index'], $body, $size, $keepAlive) as $key => $hit) {
            yield $this->processResults(['hits' => ['hits' => [$hit]]])->first();
            if ($limit > 0 && $key + 1 >= $limit) {
                return;
            }
        }
    }

    /**
     * 跳过指定数量的记录
     */
    public function skip(int $value)
    {
        $this->offset = $value;
        return $this;
    }

    /**
     * 获取指定数量的记录
     */
    public function take(int $value)
    {
        $this->limit = $value;
        return $this;
    }

    public function getLimit(): int
    {
        return (int) $this->limit;
    }

    /**
     * 设置 search_after 分页的排序值
     * @param array $searchAfter
     * @return $this
     */
    public function searchAfter(array $searchAfter)
    {
        $this->searchAfter = $searchAfter;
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
        $requestedPerPage = request()->input('pageSize', $perPage);
        // 已有游标时继续当前遍历，避免切换为独立的 Scroll 会话。
        if (!empty($this->searchAfter) || !empty(request()->input('last_sort'))) {
            return $this->paginate($requestedPerPage);
        }

        $page = request()->page ?? 1;
        $total = $this->count();
        if ($total <= 10000 && $page <= 10) {
            return $this->paginate($requestedPerPage);
        }

        if ($total <= 200000) {
            Log::warning('Missing last_sort parameter for deep pagination', [
                'page' => $page,
                'total' => $total
            ]);
            return $this->paginate($requestedPerPage);
        }

        return $this->scrollPaginate($requestedPerPage);
    }

    public function paginate(int $perPage = 15, $page = null, $columns = ['*'])
    {
        try {
            $page = max(1, (int) ($page ?? request()->input('page', 1)));
            if ($columns !== ['*']) {
                $this->select($columns);
            }
            $cursor = SearchAfterPaginator::cursor(request()->input('last_sort'));
            if ($cursor !== null) {
                $this->searchAfter($cursor);
            }
            [$page, $perPage] = SearchAfterPaginator::window(
                $page,
                $perPage,
                !empty($this->searchAfter),
                $this->config['max_result_window'],
                $this->config['throw_exceptions'],
                $this->index,
            );
            $this->take($perPage);

            [$items, $total] = $this->pageData($page, $perPage, function (array $params, array $countParams) {
                $total = $this->queryTotal($countParams);
                $this->logQuery($params);
                return [$this->processResults($this->client->search($params)), $total];
            });
            return SearchAfterPaginator::make($items, $total, $perPage, $page, $this->getLastSortValue($items));
        } catch (InvalidArgumentException $e) {
            // 调用方写错了查询，不属于「ES 不可达」的降级范围；吞掉等于又回到静默出错
            throw $e;
        } catch (Throwable $e) {
            $errorMsg = "ES Paginate failed: {$e->getMessage()}";
            Log::error($errorMsg, [
                'exception' => $e,
                'index' => $this->index,
                'page' => $page ?? 1,
                'per_page' => $perPage
            ]);

            if ($this->config['throw_exceptions']) {
                throw new RuntimeException($errorMsg, 500, $e);
            }

            return new LengthAwarePaginator([], 0, $perPage);
        }
    }

    /** @return array{search: array, count: array} */
    private function pageRequests(int $page, int $perPage): array
    {
        $count = $this->preparedParams(true);
        $params = $this->preparedParams();
        if (empty($this->searchAfter)) {
            $params['from'] = ($page - 1) * $perPage;
        }
        return ['search' => $params, 'count' => $count];
    }

    /** 默认通过 session 维护 scroll_id，只允许顺序翻页。 */
    public function scrollPaginate(int $perPage = 15, string $scroll = '1m', $storeScrollIdCallback = null)
    {
        try {
            $total = $this->queryTotal();
            $page = min(max(1, (int) (request()->page ?? 1)), max(1, (int) ceil($total / $perPage)));
            $paginator = new ScrollPaginator($this->client);
            $response = $paginator->fetch($page, $scroll, function () use ($perPage, $scroll) {
                $params = $this->preparedParams();
                $params['size'] = $perPage;
                $params['scroll'] = $scroll;
                $this->logQuery($params);
                return $this->client->search($params);
            }, $storeScrollIdCallback);

            return new LengthAwarePaginator(
                $this->processResults($response),
                $total,
                $perPage,
                $page,
                ['path' => request()->url(), 'query' => request()->query()]
            );
        } catch (InvalidArgumentException $e) {
            // 调用方写错了查询，不参与降级
            throw $e;
        } catch (Throwable $e) {
            $errorMsg = "ES Scroll Paginate failed: {$e->getMessage()}";
            Log::error($errorMsg, ['exception' => $e]);

            if ($this->config['throw_exceptions']) {
                throw new \RuntimeException($errorMsg, 500, $e);
            }

            return new LengthAwarePaginator([], 0, $perPage);
        }
    }

    public function clearScroll($scrollId)
    {
        return (new ScrollPaginator($this->client))->clear($scrollId);
    }
}
