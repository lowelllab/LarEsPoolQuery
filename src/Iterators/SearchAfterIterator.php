<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Iterators;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Iterator;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPage;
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
        // 副本保留初始游标或偏移。每轮遍历都从这个位置开始，预读行不跨轮缓存。
        $this->builder = (clone $builder)->withCache(false);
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
        $this->initialized = true;
        $this->fetchPage(null);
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
        try {
            $page = $this->builder->readIteratorPage($cursor);
        } catch (Throwable $error) {
            // 失败后不能让 valid() 再次交付上一页或隐式重试。调用方仍可显式 rewind()。
            $this->currentPage = new Collection();
            $this->nextCursor = null;
            if ($error instanceof InvalidArgumentException) {
                throw $error;
            }
            throw new RuntimeException('SearchAfterIterator failed: ' . $error->getMessage(), 500, $error);
        }

        $this->currentPage = $page->items;
        $this->nextCursor = $page->hasMore ? $page->lastSort : null;
    }

    public function setPageSize(int $limit): self
    {
        SearchAfterPage::requestSize($limit, $this->builder->maxResultWindow());
        $this->builder->take($limit);
        return $this;
    }
}
