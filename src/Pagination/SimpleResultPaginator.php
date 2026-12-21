<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;

/** @internal 免总数分页只生成窗口内的页码链接。 */
final class SimpleResultPaginator extends Paginator
{
    public function __construct(
        Collection $items,
        int $perPage,
        int $page,
        PaginationContext $context,
        private readonly int $maxPage,
    ) {
        parent::__construct($items, $perPage, $page, ['path' => $context->path]);
        $this->appends($context->query);
    }

    protected function addQuery($key, $value)
    {
        return in_array($key, ['last_sort', 'scroll_token'], true) ? $this : parent::addQuery($key, $value);
    }

    /** @return string|null 窗口外的页码没有链接。 */
    public function url($page)
    {
        return $page > $this->maxPage ? null : parent::url($page);
    }
}
