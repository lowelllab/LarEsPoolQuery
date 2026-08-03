<?php

namespace Lowell\EsQueryBuilder\Iterators;

use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Illuminate\Support\Collection;
use Iterator;
use Illuminate\Support\Facades\Log;

/**
 * SearchAfterIterator 迭代器类
 * 自动处理 Elasticsearch 的 search_after 分页逻辑，避免深度分页性能问题
 * 局限性：不支持随机跳页（需顺序访问），但这正是search_after场景的固有特征而非缺陷！！
 */
class SearchAfterIterator implements Iterator
{
    /**
     * @var EsQueryBuilderIntegrated 克隆后的查询构建器实例，避免污染原实例
     */
    private $builder;

    /**
     * @var Collection 当前页数据集合
     */
    private $currentPage;

    /**
     * @var int 迭代位置（页码，从0开始）
     */
    private $position = 0;

    /**
     * @var array|null 上一页最后一条记录的排序值数组（用于定位下一页）
     */
    private $lastSortValues;

    /**
     * @var bool 是否已完成初始化
     */
    private $initialized = false;

    /**
     * 构造函数
     *
     * @param EsQueryBuilderIntegrated $builder 查询构建器实例
     * @throws \InvalidArgumentException 当未设置排序条件时抛出异常
     */
    public function __construct(EsQueryBuilderIntegrated $builder)
    {
        // 克隆构建器避免影响外部实例
        $this->builder = clone $builder;

        // 验证排序条件（通过公共方法getSort()获取，避免直接访问protected成员）
        if (empty($this->builder->getSort())) {
            throw new \InvalidArgumentException('使用search_after分页必须先通过orderBy()设置排序条件');
        }

        // 默认每页数量，避免 limit=0 时 search_after 不下发导致死循环
        if ($this->builder->getLimit() <= 0) {
            $this->builder->take(100);
        }

        // 初始化属性
        $this->lastSortValues = null;
        $this->currentPage = new Collection();
    }

    /**
     * 获取当前页数据
     *
     * @return Collection
     */
    public function current(): Collection
    {
        return $this->currentPage;
    }

    /**
     * 获取当前迭代位置（页码）
     *
     * @return int
     */
    public function key(): int
    {
        return $this->position;
    }

    /**
     * 移动到下一页
     */
    public function next(): void
    {
        // 提取当前页最后一条记录的排序值（_sort 为 ES 元数据，不会被同名 _source 字段遮蔽）
        $lastRecord = $this->currentPage->last();
        $this->lastSortValues = is_array($lastRecord)
            ? ($lastRecord['_sort'] ?? $lastRecord['sort'] ?? null)
            : null;

        // 获取下一页数据
        $this->currentPage = $this->fetchPage();
        $this->position++;
    }

    /**
     * 重置迭代器（回到第一页）
     */
    public function rewind(): void
    {
        $this->position = 0;
        $this->lastSortValues = null;
        // 同时清掉构建器上的游标，否则「回到第一页」仍会带上一次的 search_after
        $this->builder->clearSearchAfter();
        $this->currentPage = $this->fetchPage();
        $this->initialized = true;
    }

    /**
     * 验证当前页是否有效（是否有数据）
     *
     * @return bool
     */
    public function valid(): bool
    {
        // 确保迭代器已初始化
        if (!$this->initialized) {
            $this->rewind();
        }

        // 当当前页为空时终止迭代
        return !$this->currentPage->isEmpty();
    }

    /**
     * 从Elasticsearch获取当前页数据
     *
     * @return Collection
     */
    private function fetchPage(): Collection
    {
        try {
            // 设置search_after参数
            if ($this->lastSortValues !== null) {
                $this->builder->searchAfter($this->lastSortValues);
                Log::debug('SearchAfterIterator: Using search_after', ['values' => $this->lastSortValues]);
            }
            // 执行查询并返回结果
            $result = $this->builder->get();
            Log::debug('SearchAfterIterator: Fetched page', ['count' => $result->count()]);
            return $result;
        } catch (\Throwable $e) {
            Log::error('SearchAfterIterator failed', [
                'page' => $this->position + 1,
                'error' => $e->getMessage(),
                'last_sort' => $this->lastSortValues
            ]);
            // 不能把失败当成「取完了」，否则调用方会静默丢数据
            throw new \RuntimeException('SearchAfterIterator failed: ' . $e->getMessage(), 500, $e);
        }
    }

    /**
     * 动态调整每页数量
     * 需确保排序字段唯一（建议添加 _id 作为辅助排序），否则可能出现重复或遗漏。
     * @param int $limit 每页记录数
     * @return $this
     */
    public function setPageSize(int $limit): self
    {
        if ($limit > 0) {
            $this->builder->take($limit);
        }
        return $this;
    }
}
