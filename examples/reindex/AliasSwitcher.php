<?php

declare(strict_types=1);

namespace Examples\Reindex;

/**
 * 原子别名切换（宿主伪代码骨架，非 autoload）。
 */
final class AliasSwitcher
{
    /** @param object $client 官方 ES Client（7.17/8/9） */
    public function __construct(
        private object $client,
    ) {
    }

    /**
     * 成功切过别名的索引会被打上历史标记别名，供清理时区分「成功」与「失败待排查」。
     */
    public static function historyAlias(string $alias): string
    {
        return $alias . '__history';
    }

    /**
     * 将 alias 原子切到 $newIndex：移除它当前指向的**全部**索引，再指向新索引。
     * 同一请求内完成，避免出现别名同时命中新旧索引的中间态。
     */
    public function switchTo(string $alias, string $newIndex): void
    {
        $actions = [];
        foreach ($this->indexesFor($alias) as $current) {
            if ($current !== $newIndex) {
                $actions[] = ['remove' => ['index' => $current, 'alias' => $alias]];
            }
        }
        $actions[] = ['add' => ['index' => $newIndex, 'alias' => $alias]];
        $actions[] = ['add' => ['index' => $newIndex, 'alias' => self::historyAlias($alias)]];

        $this->client->indices()->updateAliases([
            'body' => ['actions' => $actions],
        ]);
    }

    /**
     * 别名当前指向的物理索引（正常应为 0 或 1 个）。
     *
     * @return list<string>
     */
    public function indexesFor(string $alias): array
    {
        try {
            $response = $this->client->indices()->getAlias(['name' => $alias]);
        } catch (\Throwable) {
            return [];
        }

        $data = is_object($response) && method_exists($response, 'asArray')
            ? $response->asArray()
            : (array) $response;

        $indexes = array_keys($data);
        sort($indexes);

        return array_values($indexes);
    }

    public function currentIndex(string $alias): ?string
    {
        return $this->indexesFor($alias)[0] ?? null;
    }
}
