<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Cache;

use Closure;
use InvalidArgumentException;
use Throwable;

/** @internal 一个客户端的一类元数据。PHP 有序数组的首项是最近最少使用项，包括尚未返回的请求。 */
final class MetadataCache
{
    /** @var array<string, array{ticket:int, started:float, expires:float, generation:array|int|null, value:?array}> */
    private array $entries = [];
    private int $misses = 0;
    private int $hits = 0;
    private int $evictions = 0;
    private int $expirations = 0;
    private int $invalidations = 0;
    private int $bypasses = 0;

    public static function nonNegativeInt(mixed $value, string $name): int
    {
        if ((!is_int($value) && !is_string($value))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new InvalidArgumentException("{$name} must be a non-negative integer.");
        }
        return (int) $value;
    }

    /**
     * 读取和写入时采用较短的 TTL，命中仅改变顺序。闭包只在调用期间使用，不能通过弱引用表持有客户端。
     * @return array{value:array, expires:float}
     */
    public function remember(
        string $key,
        int $capacity,
        int $ttl,
        Closure $load,
        array|int|null $generation = null,
        ?Closure $accept = null,
    ): array {
        if ($capacity < 0 || $ttl < 0) {
            throw new InvalidArgumentException('Metadata cache capacity and TTL must be non-negative.');
        }
        $now = hrtime(true) / 1e9;
        if (!$capacity || !$ttl) {
            $this->trim($capacity);
            if (isset($this->entries[$key])) {
                unset($this->entries[$key]);
                ++$this->invalidations;
            }
            ++$this->bypasses;
            return ['value' => $load(), 'expires' => INF];
        }

        $entry = $this->entries[$key] ?? null;
        unset($this->entries[$key]);
        if ($entry !== null && $entry['value'] !== null) {
            $expires = min($entry['expires'], $entry['started'] + $ttl);
            if ($entry['generation'] !== $generation || ($accept !== null && !$accept($entry['value']))) {
                ++$this->invalidations;
            } elseif ($now >= $expires) {
                ++$this->expirations;
            } else {
                ++$this->hits;
                $this->entries[$key] = $entry;
                $this->trim($capacity);
                return ['value' => $entry['value'], 'expires' => $expires];
            }
        }

        $ticket = ++$this->misses;
        $expires = $now + $ttl;
        $this->entries[$key] = ['ticket' => $ticket, 'started' => $now, 'expires' => $expires,
            'generation' => $generation, 'value' => null];
        $this->trim($capacity);
        try {
            $value = $load();
        } catch (Throwable $error) {
            if (($this->entries[$key]['ticket'] ?? null) === $ticket) {
                unset($this->entries[$key]);
            }
            throw $error;
        }
        // Fiber 等待期间可能已刷新、清理或淘汰该键。迟到的请求不能覆盖新值，也不能重新占用容量。
        $latest = $this->entries[$key] ?? null;
        if (($latest['ticket'] ?? null) === $ticket) {
            $this->entries[$key]['value'] = $value;
        } elseif ($latest !== null && $latest['value'] !== null && $latest['generation'] === $generation
            && ($accept === null || $accept($latest['value']))) {
            return ['value' => $latest['value'], 'expires' => min($latest['expires'], $latest['started'] + $ttl)];
        }
        return compact('value', 'expires');
    }

    private function trim(int $capacity): void
    {
        while (count($this->entries) > $capacity) {
            unset($this->entries[array_key_first($this->entries)]);
            ++$this->evictions;
        }
    }

    /** 尚未返回的映射无法确定物理来源，清理时同样禁止回填。 */
    public function invalidate(?Closure $matches = null): void
    {
        foreach ($this->entries as $key => $entry) {
            if ($matches === null || $entry['value'] === null || $matches($entry['value'])) {
                unset($this->entries[$key]);
                ++$this->invalidations;
            }
        }
    }

    public function stats(): array
    {
        return [
            'entries' => count($this->entries), 'hits' => $this->hits, 'misses' => $this->misses,
            'evictions' => $this->evictions, 'expirations' => $this->expirations,
            'invalidations' => $this->invalidations, 'bypasses' => $this->bypasses,
        ];
    }
}
