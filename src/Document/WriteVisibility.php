<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Support\WriteGuard;

/** @internal searchable 让 ES 在写入可搜索后再响应，管理器收到响应后才失效缓存。 */
final readonly class WriteVisibility
{
    private bool $searchable;

    public function __construct(
        string $visibility,
        private bool|string|null $refresh,
        private bool|string|null $byQueryRefresh = null,
    ) {
        $this->searchable = match ($visibility) {
            'eventual' => false,
            'searchable' => true,
            default => throw new InvalidArgumentException('Write visibility must be eventual or searchable.'),
        };

        // 构造时即拒绝相互冲突的策略，不能靠单次调用覆盖掩盖错误配置。
        if ($this->searchable && (!in_array($refresh, [null, true, 'true', 'wait_for'], true)
            || !in_array($byQueryRefresh, [null, true, 'true'], true))) {
            throw new InvalidArgumentException(
                'Searchable writes require refresh=true or wait_for and by_query_refresh=true when configured.'
            );
        }
    }

    /** @param list<string> $allowed */
    public function options(array $options, array $allowed, bool $byQuery = false): array
    {
        $default = $byQuery ? $this->byQueryRefresh : $this->refresh;
        if ($this->searchable) {
            $default ??= $byQuery ? true : 'wait_for';
        }
        $options = WriteGuard::options($options, $allowed, $default);
        if ($this->searchable && $options['refresh'] === false) {
            throw new InvalidArgumentException('Searchable writes cannot disable refresh.');
        }
        if ($byQuery && ($options['refresh'] ?? null) === 'wait_for') {
            throw new InvalidArgumentException('By-query refresh only accepts true or false.');
        }
        return $options;
    }
}
