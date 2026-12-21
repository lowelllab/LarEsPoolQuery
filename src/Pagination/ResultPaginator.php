<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Pagination\LengthAwarePaginator;

/** 页码模式保留 Laravel 原有链接。单向游标只能生成下一页链接。 */
final class ResultPaginator extends LengthAwarePaginator
{
    public ?array $last_sort = null;
    public ?string $scroll_token = null;

    private ?bool $canAdvance = null;

    public function __construct(
        $items,
        $total,
        $perPage,
        $currentPage = null,
        array $options = [],
        private readonly ?int $maxPage = null,
    ) {
        unset($options['query']['page'], $options['query']['last_sort'], $options['query']['scroll_token']);
        parent::__construct($items, $total, $perPage, $currentPage, $options);
        // total 仍然是全部命中数。Laravel 的数字链接和末页链接只覆盖可读取的窗口。
        if ($maxPage !== null) {
            $this->lastPage = min($this->lastPage, $maxPage);
        }
    }

    /** @internal 分组估算偏小时保留实测下一页，偏大时在真实末页停止。保留普通页码和回退链接。 */
    public function observeNextGroup(bool $more): void
    {
        $this->lastPage = $more
            ? max($this->lastPage, $this->currentPage() + 1)
            : ($this->items->isNotEmpty() ? $this->currentPage() : min($this->lastPage, $this->currentPage()));
    }

    /** @internal */
    public function forwardOnly(array $params, ?bool $hasMore = null): self
    {
        $this->canAdvance = $hasMore ?? parent::hasMorePages();
        $this->query = array_merge($this->query, $params);
        return $this;
    }

    /** 防止 withQueryString() 将请求中的旧游标重新写回链接。 */
    protected function addQuery($key, $value)
    {
        return in_array($key, ['last_sort', 'scroll_token'], true) ? $this : parent::addQuery($key, $value);
    }

    public function hasMorePages()
    {
        return $this->canAdvance ?? parent::hasMorePages();
    }

    /** Laravel 的分页模板用此方法决定是否渲染可点击的上一页。 */
    public function onFirstPage()
    {
        return $this->canAdvance !== null || parent::onFirstPage();
    }

    /** @return string|null 不可达的页码或游标没有链接。 */
    public function url($page)
    {
        if ($this->maxPage !== null && $page > $this->maxPage) {
            return null;
        }
        if ($this->canAdvance !== null && (!$this->canAdvance || $page !== $this->currentPage() + 1)) {
            return null;
        }
        return parent::url($page);
    }

    protected function elements()
    {
        return $this->canAdvance === null ? parent::elements() : [];
    }

    public function linkCollection()
    {
        $links = parent::linkCollection();
        return $this->canAdvance === null ? $links : $links->whereNotNull('url')->values();
    }

    public function toArray()
    {
        $data = parent::toArray();
        if ($this->canAdvance !== null) {
            $data['first_page_url'] = $data['last_page_url'] = null;
        }
        return $data;
    }
}
