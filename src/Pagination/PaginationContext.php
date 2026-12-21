<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Pagination;

use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;

/**
 * 只保存本次分页所需的输入和链接参数。独立使用时由调用方提供可信路径和可公开的查询参数。
 */
final class PaginationContext
{
    public function __construct(
        public readonly string $path = '/',
        public readonly array $query = [],
        private readonly ?array $input = null,
    ) {
    }

    /** @internal 每次分页时获取当前请求，避免常驻进程复用上一次的链接。 */
    public static function resolve(mixed $context): self
    {
        if ($context instanceof self) {
            return $context;
        }
        if ($context !== null) {
            throw new InvalidArgumentException('pagination_context must be a PaginationContext.');
        }
        $app = Facade::getFacadeApplication();
        if (!$app?->bound('request')) {
            return new self();
        }
        $request = $app['request'];
        $input = [];
        foreach (['page', 'pageSize', 'last_sort', 'scroll_token'] as $key) {
            if ($request->has($key)) {
                $input[$key] = $request->input($key);
            }
        }
        return new self($request->url(), $request->query(), $input);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->input ?? $this->query);
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->has($key) ? ($this->input ?? $this->query)[$key] : $default;
    }

    public function options(): array
    {
        return ['path' => $this->path, 'query' => $this->query];
    }
}
