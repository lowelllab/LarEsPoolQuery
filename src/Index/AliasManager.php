<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Index;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Support\QueryStructure;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use RuntimeException;
use UnexpectedValueException;

/** 别名操作只允许建立或移除关联，不允许删除物理索引。 */
final class AliasManager
{
    public function __construct(private readonly IndexClientInterface $client)
    {
    }

    public function exists(string $alias, ?string $index = null): bool
    {
        WriteGuard::target($alias);
        $params = ['name' => $alias];
        if ($index !== null) {
            WriteGuard::target($index);
            $params['index'] = $index;
        }
        return $this->client->aliasExists($params);
    }

    public function get(string $alias): array
    {
        WriteGuard::target($alias);
        return $this->client->getAlias(['name' => $alias]);
    }

    /** @return list<string> 别名不存在时返回空列表。 */
    public function indexesFor(string $alias): array
    {
        return array_map('strval', array_keys($this->bindings($alias)));
    }

    public function add(string $alias, string $index, array $options = []): array
    {
        return $this->update([
            ['add' => ['index' => $index, 'alias' => $alias] + self::normalizeOptions($options)],
        ]);
    }

    public function remove(string $alias, string $index): array
    {
        return $this->update([['remove' => ['index' => $index, 'alias' => $alias]]]);
    }

    /**
     * 在一次 _aliases 请求内移除旧关联并添加新关联。
     * 保留原有过滤、路由等配置，多个来源有冲突时要求显式指定。
     */
    public function switchTo(string $alias, string $newIndex, array $options = []): array
    {
        WriteGuard::target($newIndex);
        $options = self::normalizeOptions($options);
        $actions = [];
        $inherited = null;
        foreach ($this->bindings($alias) as $index => $existing) {
            $index = (string) $index;
            if ($index !== $newIndex) {
                $actions[] = ['remove' => ['index' => $index, 'alias' => $alias]];
            }
            if (isset($options['routing'])) {
                unset($existing['index_routing'], $existing['search_routing']);
            }
            $remaining = array_diff_key($existing, $options);
            ksort($remaining);
            if ($inherited !== null && $remaining !== $inherited) {
                throw new InvalidArgumentException(
                    "Alias {$alias} has different options across indices. Explicitly supply the conflicting options."
                );
            }
            $inherited = $remaining;
        }
        if (is_array($inherited['filter'] ?? null)) {
            // 比较完所有来源再恢复对象，避免不同 stdClass 实例被判为配置冲突。
            $inherited['filter'] = self::restoreQueryObjects($inherited['filter']);
        }
        $actions[] = ['add' => ['index' => $newIndex, 'alias' => $alias] + $options + ($inherited ?? [])];
        return $this->update($actions);
    }

    /**
     * SDK 将 {} 和 [] 都解码为空数组。只沿查询子句恢复对象，不能改写 terms
     * 的候选列表、脚本参数等业务值，即使字段名恰好是 match_all 或 bool。
     */
    private static function restoreQueryObjects(array $query): array
    {
        if (array_is_list($query)) {
            return array_map(static fn ($child) => is_array($child) ? self::restoreQueryObjects($child) : $child, $query);
        }
        $type = array_key_first($query);
        $body = $query[$type];
        if (count($query) !== 1 || !is_array($body)) {
            return $query;
        }
        if ($body === []) {
            return [$type => (object) []];
        }

        foreach (QueryStructure::childKeys($type) as $key) {
            if (is_array($body[$key] ?? null)) {
                $body[$key] = self::restoreQueryObjects($body[$key]);
            }
        }
        if ($type === 'function_score' && is_array($body['functions'] ?? null)) {
            foreach ($body['functions'] as $i => $function) {
                if (is_array($function) && is_array($function['filter'] ?? null)) {
                    $body['functions'][$i]['filter'] = self::restoreQueryObjects($function['filter']);
                }
            }
        }
        return [$type => $body];
    }

    /**
     * @param list<array{add:array}|array{remove:array}> $actions 每项明确指定 index 和 alias。
     */
    public function update(array $actions): array
    {
        if (!$actions || !array_is_list($actions)) {
            throw new InvalidArgumentException('Alias actions must be a non-empty list.');
        }
        $targets = [];
        foreach ($actions as $offset => $action) {
            if (!is_array($action) || count($action) !== 1 || (!isset($action['add']) && !isset($action['remove']))) {
                throw new InvalidArgumentException('Only a single add or remove per alias action is allowed.');
            }
            $verb = array_key_first($action);
            $params = $action[$verb];
            if (!is_array($params) || !is_string($params['index'] ?? null) || !is_string($params['alias'] ?? null)) {
                throw new InvalidArgumentException('Each alias action requires a single index and alias.');
            }
            $index = $params['index'];
            $alias = $params['alias'];
            WriteGuard::target($index);
            WriteGuard::target($alias);
            $targets[] = $index;
            $targets[] = $alias;
            unset($params['index'], $params['alias']);
            if ($verb === 'add') {
                $params = self::normalizeOptions($params);
            } else {
                // 防止旧绑定已被并发移除时，ES 仍执行同一请求的 add。
                if ($params !== [] && $params !== ['must_exist' => true]) {
                    throw new InvalidArgumentException('Alias removal requires must_exist=true and no other options.');
                }
                $params = ['must_exist' => true];
            }
            $actions[$offset] = [$verb => ['index' => $index, 'alias' => $alias] + $params];
        }

        try {
            $response = $this->client->updateAliases(['body' => ['actions' => $actions]]);
        } finally {
            // 部分失败或响应丢失时也可能已有动作生效。
            WriteCacheInvalidator::metadataChanged($this->client, ...$targets);
        }
        if (($response['errors'] ?? false) !== false || ($response['acknowledged'] ?? null) !== true) {
            throw new RuntimeException('Alias update failed or was not acknowledged. Check the aliases before retrying.');
        }
        return $response;
    }

    /** @internal 与创建索引时的 aliases 选项共用。 */
    public static function normalizeOptions(array $options): array
    {
        $options = WriteGuard::options($options, [
            'filter', 'routing', 'index_routing', 'search_routing', 'is_hidden', 'is_write_index',
        ]);
        foreach (['is_hidden', 'is_write_index'] as $key) {
            if (array_key_exists($key, $options)) {
                if (!in_array($options[$key], [true, false, 'true', 'false'], true)) {
                    throw new InvalidArgumentException("Alias option {$key} must be a boolean.");
                }
                $options[$key] = in_array($options[$key], [true, 'true'], true);
            }
        }
        foreach (['routing', 'index_routing', 'search_routing'] as $key) {
            if (isset($options[$key])) {
                $value = $options[$key];
                if ((!is_string($value) && !is_int($value)) || trim((string) $value) === '') {
                    throw new InvalidArgumentException("Alias option {$key} must be a non-empty routing value.");
                }
                $options[$key] = (string) $value;
            }
        }
        if (array_key_exists('filter', $options) && (!is_array($options['filter']) || array_is_list($options['filter']))) {
            throw new InvalidArgumentException('Alias filter must be a non-empty query object.');
        }
        return $options;
    }

    /** @return array<string, array> 索引名对应的别名选项 */
    private function bindings(string $alias): array
    {
        if (!$this->exists($alias)) {
            return [];
        }

        $bindings = [];
        foreach ($this->get($alias) as $index => $metadata) {
            $options = $metadata['aliases'][$alias] ?? null;
            if (!is_array($options)) {
                throw new UnexpectedValueException("Missing metadata for alias {$alias} on index {$index}.");
            }
            $bindings[$index] = $options;
        }
        if (!$bindings) {
            throw new UnexpectedValueException("Elasticsearch returned no bindings for alias {$alias}.");
        }
        ksort($bindings, SORT_STRING);
        return $bindings;
    }
}
