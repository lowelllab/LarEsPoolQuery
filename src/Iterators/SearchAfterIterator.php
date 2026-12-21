<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Iterators;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Iterator;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPage;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use RuntimeException;
use Throwable;

/**
 * 顺序返回整页记录。最后一个排序字段建议使用可排序且唯一的业务键。
 * 存在并发写入时需要一致快照，请使用 QueryBuilder::pitIterator()。
 *
 * @implements Iterator<int, Collection>
 */
class SearchAfterIterator implements Iterator
{
    private QueryBuilder $builder;
    private Collection $currentPage;
    private int $position = 0;
    private bool $initialized = false;
    private ?array $nextCursor = null;

    public function __construct(QueryBuilder $builder)
    {
        if (!$builder->getSort()) {
            throw new InvalidArgumentException('使用 search_after 分页必须先通过 orderBy() 设置排序条件');
        }
        // 游标和预读行必须来自同一轮读取，避免跨轮拼接不同时间的缓存。
        $this->builder = (clone $builder)->withCache(false)->clearSearchAfter();
        $this->setPageSize($builder->getLimit() ?: min(100, $builder->maxResultWindow()));
        $this->currentPage = new Collection();
    }

    public function current(): Collection
    {
        return $this->currentPage;
    }

    public function key(): int
    {
        return $this->position;
    }

    public function next(): void
    {
        if ($this->nextCursor === null) {
            $this->currentPage = new Collection();
        } else {
            $this->fetchPage($this->nextCursor);
        }
        ++$this->position;
    }

    public function rewind(): void
    {
        $this->position = 0;
        $this->fetchPage(null);
        $this->initialized = true;
    }

    public function valid(): bool
    {
        if (!$this->initialized) {
            $this->rewind();
        }
        return $this->currentPage->isNotEmpty();
    }

    private function fetchPage(?array $cursor): void
    {
        $size = $this->builder->getLimit();
        try {
            $rows = SearchAfterPage::read(
                $cursor,
                SearchAfterPaginator::sortWidth($this->builder->getSort()),
                $size,
                $this->builder->maxResultWindow(),
                function (?array $after, int $limit): Collection {
                    $query = clone $this->builder;
                    if ($after !== null) {
                        $query->skip(0)->searchAfter($after);
                    }
                    return $query->take($limit)->get();
                },
            );
        } catch (InvalidArgumentException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new RuntimeException('SearchAfterIterator failed: ' . $error->getMessage(), 500, $error);
        }

        $this->currentPage = $rows->take($size);
        $this->nextCursor = $rows->count() > $size ? $this->builder->getLastSortValue($this->currentPage) : null;
    }

    public function setPageSize(int $limit): self
    {
        SearchAfterPage::requestSize($limit, $this->builder->maxResultWindow());
        $this->builder->take($limit);
        return $this;
    }
}
