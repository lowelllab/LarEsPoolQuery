<?php

namespace Lowell\EsQueryBuilder\Cache;

use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Cache\TaggedCache;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Pagination\SearchAfterPaginator;
use ReflectionReference;
use stdClass;
use Throwable;
use WeakMap;

/** @internal 按请求快照读写同一版本的键，失效时在途查询只能回填旧版本。 */
final class QueryCacheManager
{
    private readonly Repository $cache;
    /** @var WeakMap<Repository, array<string, stdClass>>|null 未补偿的版本不能用于读写结果。 */
    private static ?WeakMap $pending = null;

    public static function indexKey(string $index): string
    {
        return 'es_index_cache_version:' . $index;
    }

    public static function mappingKey(string $index): string
    {
        return 'es_mapping_cache_version:' . $index;
    }

    /** 映射代次独立于结果缓存。 */
    public static function mappingVersion(string $index, Repository $cache, bool $initialize): ?int
    {
        return self::mappingGeneration($index, $cache, $initialize)[0] ?? null;
    }

    /** @return array{?int,?int}|null 同时追踪单个目标和元数据不完整时的共享版本。 */
    public static function mappingGeneration(string $index, Repository $cache, bool $initialize): ?array
    {
        try {
            // ArrayStore 只在当前进程使用，本地 revision 已覆盖初始化和失效。
            $store = $cache->getStore();
            if ($store instanceof ArrayStore) {
                return null;
            }
            $key = self::mappingKey($index);
            if (!$initialize && !$store instanceof LockProvider) {
                // 只读仓库仍可观察宿主发布的版本。
                return [self::observeVersion($key, $cache), null];
            }
            // 关闭结果缓存时仍会复用进程内 Mapping。缺失的代次必须有新的起点，
            // 否则首次写入后又被逐出的版本键与从未初始化的键都会读到 null。
            $topology = self::indexKey(WriteCacheInvalidator::TOPOLOGY);
            $versions = self::versions([$key, $topology], $cache);
            return [$versions[$key], $versions[$topology]];
        } catch (Throwable $error) {
            throw new CacheUnavailable('Cannot read mapping generation.', 0, $error);
        }
    }

    private static function observeVersion(string $key, Repository $cache): ?int
    {
        if (isset(self::$pending[$cache][$key])) {
            throw new CacheUnavailable('Pending mapping invalidation.');
        }
        $value = $cache->get($key);
        return $value === null ? null : self::parseVersion($value);
    }

    /**
     * @param null|Closure(bool, string, array=): void $signal
     * @param null|Closure(array, array): bool $validPage
     */
    public function __construct(
        private readonly string $pageKey,
        private readonly ?string $fullKey = null,
        private readonly ?Closure $signal = null,
        ?Repository $cache = null,
        private readonly ?int $maxRows = null,
        private readonly ?int $maxBytes = null,
        private readonly bool $measure = false,
        private readonly ?Closure $validPage = null,
    ) {
        $this->cache = $cache ?? ClientCache::defaultRepository() ?? throw new CacheUnavailable('No cache repository.');
    }

    public static function version(string $key, ?Repository $cache = null): int
    {
        try {
            $cache ??= ClientCache::defaultRepository() ?? throw new CacheUnavailable('No cache repository.');
            $store = $cache->getStore();
            if (!$store instanceof LockProvider) {
                throw new CacheUnavailable('Cache store does not support locks.');
            }
            $ticket = self::$pending[$cache][$key] ?? null;
            if ($ticket !== null) {
                // 整个仓库不可用时可能连删除也失败。恢复后首次读先补偿，抢不到锁直接回源。
                $version = self::updateVersion($cache, $store, $key, true, false);
                self::resolvePending($cache, $key, $ticket);
            } else {
                $value = $cache->get($key);
                $version = $value === null
                    ? self::updateVersion($cache, $store, $key, false)
                    : self::parseVersion($value);
            }
            // 缓存事件可能重入并留下同一键的新失效任务。不能将上次读取或补偿的版本当作新值。
            if (isset(self::$pending[$cache][$key])) {
                throw new CacheUnavailable('Pending invalidation during cache version read.');
            }
            return $version;
        } catch (Throwable $error) {
            // 无法读取版本时，不能以版本 0 查找历史结果。
            throw new CacheUnavailable('Cannot read index cache version.', 0, $error);
        }
    }

    /**
     * 一次快照内去重。仅批读原生仓库，保留标签、跨槽和自定义 get() 的原有语义。
     * @param list<string> $keys
     * @return array<string,int>
     */
    public static function versions(array $keys, Repository $cache): array
    {
        $keys = array_values(array_unique($keys));
        $versions = [];
        try {
            $store = $cache->getStore();
            if (count($keys) > 1 && $cache::class === CacheRepository::class && $store instanceof LockProvider
                && self::supportsMany($store)) {
                $versions = self::batchVersions($keys, $cache, $store);
            }
            if (count($versions) !== count($keys)) {
                // 未批读的键沿用单键补偿和锁协议，按请求中的首次出现顺序合并。
                $batched = $versions;
                $versions = [];
                foreach ($keys as $key) {
                    $versions[$key] = $batched[$key] ?? self::version($key, $cache);
                }
            }
            // 后续批次或补偿写入的事件可能再次使已读键失效。保留新标记，本次请求回源。
            if (!empty(self::$pending[$cache])) {
                foreach ($keys as $key) {
                    if (isset(self::$pending[$cache][$key])) {
                        throw new CacheUnavailable('Pending invalidation during cache version snapshot.');
                    }
                }
            }
            return $versions;
        } catch (Throwable $error) {
            throw new CacheUnavailable('Cannot read cache version snapshot.', 0, $error);
        }
    }

    /** 先排除待补偿键再分批，仓库中的无关故障不影响本次读取。 */
    private static function batchVersions(array $keys, CacheRepository $cache, LockProvider $store): array
    {
        if (!empty(self::$pending[$cache])) {
            $keys = array_filter($keys, static fn ($key) => !isset(self::$pending[$cache][$key]));
            if (count($keys) < 2) {
                return [];
            }
        }
        // 限制单次命令的键数。标准仓库负责前缀、序列化和事件，缺失时仍走原初始化协议。
        $versions = [];
        foreach (array_chunk($keys, 256) as $batch) {
            $values = $cache->many($batch);
            if (count($values) !== count($batch)) {
                throw new CacheUnavailable('Incomplete cache version snapshot.');
            }
            foreach ($batch as $key) {
                if (!array_key_exists($key, $values)) {
                    throw new CacheUnavailable('Missing cache version response.');
                }
                $versions[$key] = match (true) {
                    isset(self::$pending[$cache][$key]) => self::version($key, $cache),
                    $values[$key] === null => self::updateVersion($cache, $store, $key, false),
                    default => self::parseVersion($values[$key]),
                };
            }
        }
        return $versions;
    }

    private static function supportsMany(object $store): bool
    {
        if ($store::class === FileStore::class) {
            return true;
        }
        return $store::class === RedisStore::class
            && in_array($store->connection()::class, [PhpRedisConnection::class, PredisConnection::class], true);
    }

    private static function parseVersion(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new CacheUnavailable('Invalid index cache version.');
        }
        return (int) $value;
    }

    /** 单独淘汰版本键后，首次读和首次写都必须使用新的随机起点。 */
    private static function updateVersion(Repository $cache, LockProvider $store, string $key, bool $increment, bool $wait = true): int
    {
        if ($store instanceof RedisStore && ($cache::class === CacheRepository::class || $cache instanceof TaggedCache)) {
            // 单条脚本封闭 add 和 increment 之间的淘汰窗口。返回十进制字符串，避免 Lua 浮点数截断。
            // 旧版 phpredis 可能存有序列化的整数。不能递增时重新生成代次，不能沿用旧值。
            $script = <<<'LUA'
                local current = redis.call('get', KEYS[1])
                if current and ARGV[2] == '0' then
                    return current
                end
                if current and type(redis.pcall('incr', KEYS[1])) == 'number' then
                    return redis.call('get', KEYS[1])
                end
                redis.call('setex', KEYS[1], 31536000, ARGV[1])
                return ARGV[1]
                LUA;
            $item = $cache instanceof TaggedCache ? $cache->taggedItemKey($key) : $key;
            return self::parseVersion($store->connection()->eval(
                $script, 1, $store->getPrefix() . $item, (string) random_int(1, PHP_INT_MAX >> 1), $increment ? '1' : '0',
            ));
        }

        // 并非所有仓库的 add 或 increment 都是原子操作。初始化和写后失效共用锁，锁内重新读取。
        $lock = $store->lock('lock:' . $key, 10);
        $deadline = hrtime(true) + 2_000_000_000;
        while (!$lock->get()) {
            // 普通读取抢不到初始化锁直接回源。写入保持最多 2 秒等待，兼容没有 now() 的独立宿主。
            if (!$increment || !$wait || hrtime(true) >= $deadline) {
                throw new CacheUnavailable('Cannot acquire cache version lock.');
            }
            usleep(20_000);
        }
        try {
            $value = $cache->get($key);
            if ($value !== null && !$increment) {
                return self::parseVersion($value);
            }
            $current = $value === null ? null : self::parseVersion($value);
            if ($current === PHP_INT_MAX) {
                throw new CacheUnavailable('Cache version overflow.');
            }
            $version = $current === null ? random_int(1, PHP_INT_MAX >> 1) : $current + 1;
            if ((method_exists($lock, 'isOwnedByCurrentProcess') && !$lock->isOwnedByCurrentProcess())
                || !$cache->forever($key, $version)) {
                throw new CacheUnavailable('Cache version update failed.');
            }
            return $version;
        } finally {
            $lock->release();
        }
    }

    /** 只取消本次操作开始时的标记，不能清除并发写入新增的待补偿任务。 */
    private static function resolvePending(Repository $cache, string $key, stdClass $ticket): void
    {
        $entries = self::$pending[$cache] ?? [];
        if (($entries[$key] ?? null) === $ticket) {
            unset($entries[$key]);
            self::$pending[$cache] = $entries;
        }
    }

    public static function invalidate(
        string $index,
        string $key,
        ?Repository $cache = null,
        ?object $client = null,
        bool $wait = true,
    ): bool {
        try {
            $cache ??= ClientCache::defaultRepository();
            $store = $cache?->getStore();
            if ($store instanceof LockProvider) {
                $ticket = self::$pending[$cache][$key] ?? null;
                self::updateVersion($cache, $store, $key, true, $wait);
                if ($ticket !== null) {
                    self::resolvePending($cache, $key, $ticket);
                }
                return true;
            }
            return false;
        } catch (Throwable) {
            // 失效失败时直接淘汰版本，下一次初始化使用全新随机值，所有读进程都放弃旧键。
            if ($cache === null) {
                return false;
            }
            self::$pending ??= new WeakMap();
            $ticket = new stdClass();
            self::$pending[$cache] = [$key => $ticket] + (self::$pending[$cache] ?? []);
            try {
                if ($cache->forget($key) || $cache->get($key) === null) {
                    self::resolvePending($cache, $key, $ticket);
                }
            } catch (Throwable) {
                // 保留待补偿标记，绝不重放 ES 写入。
            }
            $pending = isset(self::$pending[$cache][$key]);
            ClientCache::reportInvalidation(
                $index, $key === self::mappingKey($index) ? 'mapping_version' : 'index_version', $pending, $client,
            );
            return !$pending;
        }
    }

    /** Laravel 13 可禁止反序列化任意类。只展开标准集合，不调用宿主模型的 toArray()。 */
    private function payload(Collection|array $result, array &$metrics): ?array
    {
        $items = $result instanceof Collection ? $result : $result[0];
        if ($items::class !== Collection::class) {
            return null;
        }
        $payload = ['items' => $items->all()];
        // 先按行数判断。大集合超限时不再遍历字段或计算字节。
        $rows = count($payload['items']);
        if ($this->maxRows !== null && $rows > $this->maxRows) {
            $metrics = ['reason' => 'max_rows', 'payload_rows' => $rows];
            return null;
        }
        if (is_array($result)) {
            $payload['page'] = array_slice($result, 1);
        }
        if (!self::plainData($payload)) {
            return null;
        }
        if ($this->measure || $this->maxBytes !== null) {
            $metrics = self::dimensions($payload);
            if ($this->maxBytes !== null && $metrics['payload_bytes'] > $this->maxBytes) {
                $metrics['reason'] = 'max_bytes';
                return null;
            }
        }
        return $payload;
    }

    /** 仅在验证纯数据后调用。统一按 PHP 序列化大小计量，不依赖仓库压缩或编码设置。 */
    private static function dimensions(array $payload): array
    {
        return ['payload_rows' => count($payload['items']), 'payload_bytes' => strlen(serialize($payload))];
    }

    /** 仅允许数组、标量和 null。引用可能形成环，也可能让调用方原地改写 ArrayStore 中的数据。 */
    private static function plainData(array $values, int $depth = 0): bool
    {
        if ($depth > 512) {
            return false;
        }
        foreach ($values as $key => $value) {
            if (ReflectionReference::fromArrayElement($values, $key) !== null) {
                return false;
            }
            if (is_array($value) ? !self::plainData($value, $depth + 1) : $value !== null && !is_scalar($value)) {
                return false;
            }
        }
        return true;
    }

    /** 按调用类型重建集合，拒绝旧格式、损坏的分页元数据和被宿主禁止反序列化的对象。 */
    private function restore(mixed $payload, bool $paginate): Collection|array|null
    {
        if (!is_array($payload) || !is_array($payload['items'] ?? null)
            || count($payload) !== ($paginate ? 2 : 1) || !self::plainData($payload)) {
            return null;
        }
        if (!$paginate) {
            return new Collection($payload['items']);
        }
        $page = $payload['page'] ?? null;
        if (!is_array($page) || !array_is_list($page) || count($page) !== 3
            || !is_int($page[0]) || $page[0] < 0
            || ($page[1] !== null && !is_bool($page[1]))
            || ($page[2] !== null && !is_array($page[2]))) {
            return null;
        }
        try {
            if ($this->validPage !== null) {
                if (!($this->validPage)($payload['items'], $page)) {
                    return null;
                }
            } elseif ($page[2] !== null) {
                SearchAfterPaginator::cursor($page[2]);
            }
        } catch (InvalidArgumentException) {
            return null;
        }
        return [new Collection($payload['items']), ...$page];
    }

    /** null 切片回调表示分页缓存，数据为 [Collection, int, ?bool, ?array]。 */
    private function read(?callable $slice, array &$metrics): Collection|array|null
    {
        $started = $this->measure ? hrtime(true) : 0;
        try {
            $payload = $this->cache->get($this->pageKey);
            $hit = $this->restore($payload, $slice === null);
            $full = $hit === null && $slice !== null && $this->fullKey !== null;
            if ($full) {
                $payload = $this->cache->get($this->fullKey);
                $hit = $this->restore($payload, false);
            }
        } catch (Throwable $error) {
            throw new CacheUnavailable('Cannot read query cache.', 0, $error);
        }
        if ($hit !== null && $this->measure) {
            // 只测仓库读取与校验恢复，不把测量自身的序列化或业务切片算进去。
            $metrics = ['read_ms' => (hrtime(true) - $started) / 1e6] + self::dimensions($payload);
        }
        return $full && $hit instanceof Collection ? $slice($hit) : $hit;
    }

    public function retry(?callable $slice, int $attempts, int $delay): Collection|array|null
    {
        $delay = max(0, min(1000000, $delay));
        $started = hrtime(true);
        $waits = 0;
        $hit = null;
        $metrics = [];
        try {
            while ($waits < $attempts && $hit === null) {
                ++$waits;
                usleep($delay);
                $hit = $this->read($slice, $metrics);
                $delay = min(1000000, $delay * 2);
            }
        } finally {
            $this->signal?->__invoke($slice === null, 'wait', [
                'wait_ms' => (hrtime(true) - $started) / 1e6,
                'wait_attempts' => $waits,
            ]);
        }
        $this->signal?->__invoke($slice === null, $hit === null ? 'fallback' : 'hit', $metrics);
        return $hit;
    }

    /** $load 返回 [结果, 是否为完整集合]。分页改用 Scroll 时结果为 null，释放锁后由调用方打开独立快照。 */
    public function remember(int $ttl, int $lockTtl, callable $load, callable $wait, ?callable $slice = null): Collection|array|null
    {
        $metrics = [];
        $hit = $this->read($slice, $metrics);
        if ($hit !== null) {
            $this->signal?->__invoke($slice === null, 'hit', $metrics);
            return $hit;
        }

        try {
            $store = $this->cache->getStore();
            if (!$store instanceof LockProvider) {
                throw new CacheUnavailable('Cache store does not support locks.');
            }
            $lock = $store->lock('lock:' . $this->pageKey, $lockTtl);
            $started = hrtime(true);
            $acquired = $lock->get();
        } catch (Throwable $error) {
            throw new CacheUnavailable('Cannot acquire query cache lock.', 0, $error);
        }
        if (!$acquired) {
            return $wait();
        }
        $outcome = null;
        $cacheError = false;
        try {
            // 首次未命中到获得锁之间，前一持有者可能已写完并释放锁。
            $hit = $this->read($slice, $metrics);
            if ($hit !== null) {
                $outcome = 'hit';
                return $hit;
            }
            $outcome = 'miss';
            [$result, $complete] = $load();
            if ($result === null) {
                return null;
            }
            $key = $complete && $this->fullKey !== null ? $this->fullKey : $this->pageKey;
            try {
                $payload = $ttl > 0 ? $this->payload($result, $metrics) : null;
                if (isset($metrics['reason'])) {
                    $outcome = 'bypass';
                }
                // 超时的旧持有者不能覆盖新结果。add 也保护与其他窗口共享的 full key。
                if ($payload !== null && hrtime(true) - $started < $lockTtl * 1000000000
                    && (!method_exists($lock, 'isOwnedByCurrentProcess') || $lock->isOwnedByCurrentProcess())) {
                    $this->cache->add($key, $payload, $payload['items'] === [] ? min(60, $ttl) : $ttl);
                }
            } catch (Throwable) {
                $cacheError = true;
            }
            return $result;
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                $cacheError = true;
            }
            // 先释放锁再通知观察器，避免日志和指标回调延长临界区。
            if ($outcome !== null) {
                $this->signal?->__invoke($slice === null, $outcome, $metrics);
            }
            if ($cacheError) {
                $this->signal?->__invoke($slice === null, 'error');
            }
        }
    }
}
