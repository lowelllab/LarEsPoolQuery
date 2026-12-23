<?php

declare(strict_types=1);

// 每项固定 [旧签名, 新签名]，null 表示不在该版本中。
// 新增、删除、旧项恢复或签名再次变化都须重新审阅，不能按符号名直接放行。
return static function (int $major, string $baseline): array {
    if ($baseline === '2.1.0') {
        return [];
    }
    // 从 v1、v2.0 升级时都要检查这四项新增成员，避免下游子类的同名方法签名不相容。
    $reviewed = [];
    foreach (['Query\QueryBuilder', 'EsQueryBuilderIntegrated'] as $builder) {
        $reviewed[$builder . '::findUnique()'] = [
            null,
            'public function findUnique($id, $columns = ' . var_export(['*'], true) . '): ?Illuminate\Support\Collection',
        ];
        $reviewed[$builder . '::withIndexMetadata()'] = [null, 'public function withIndexMetadata(bool $enabled = true): static'];
    }
    if ($baseline === '2.0.0') {
        return $reviewed;
    }
    if ($baseline !== '1.0.0') {
        throw new InvalidArgumentException('Unknown API baseline.');
    }
    $reviewed += [
        // final 类的可选尾参，原有调用不必传入。
        'Advanced\PointInTime::iterate()' => [
            'public function iterate(string $index, array $body = [], int $pageSize = 500, string $keepAlive = \'1m\'): Generator',
            'public function iterate(string $index, array $body = [], int $pageSize = 500, string $keepAlive = \'1m\', bool $strict = false): Generator',
        ],
        'Document\BulkManager::__construct()' => [
            'public function __construct(Lowell\EsQueryBuilder\Contracts\DocumentClientInterface $client, string|bool|null $defaultRefresh = null)',
            'public function __construct(Lowell\EsQueryBuilder\Contracts\DocumentClientInterface $client, string|bool|null $defaultRefresh = null, string $visibility = \'eventual\')',
        ],
        'Document\DocumentManager::__construct()' => [
            'public function __construct(Lowell\EsQueryBuilder\Contracts\DocumentClientInterface $client, string|bool|null $defaultRefresh = null, string|bool|null $defaultByQueryRefresh = null)',
            'public function __construct(Lowell\EsQueryBuilder\Contracts\DocumentClientInterface $client, string|bool|null $defaultRefresh = null, string|bool|null $defaultByQueryRefresh = null, string $visibility = \'eventual\')',
        ],
        'Observability\Telemetry::request()' => [
            'public function request(array $event): void',
            'public function request(array $event, mixed $queryBody = null): void',
        ],
        'Cache\ClientCache::forInvalidation()' => [null, 'public static function forInvalidation(object $client, array $targets, bool $metadata): ?Illuminate\Contracts\Cache\Repository'],
        'Cache\ClientCache::hasCache()' => [null, 'public static function hasCache(object $client): bool'],
        'Cache\ClientCache::onInvalidationFailure()' => [null, 'public static function onInvalidationFailure(object $client, callable $handler): void'],
        'Cache\ClientCache::reportFailure()' => [null, 'public static function reportFailure(object $client, string $index): void'],
        'Cache\ClientCache::reportInvalidation()' => [null, 'public static function reportInvalidation(string $index, string $kind, bool $pending, ?object $client): void'],
        'Observability\Telemetry::complexity()' => [null, 'public function complexity(array $stats, bool $rejected): void'],
        'Pagination\ResultPaginator::observeNextGroup()' => [null, 'public function observeNextGroup(bool $more): void'],
    ];
    foreach (['Query\QueryBuilder', 'EsQueryBuilderIntegrated'] as $builder) {
        // 旧覆盖方法必须同步更新签名，包括标为 @internal 的 public 方法。
        $reviewed[$builder . '::pitIterator()'] = [
            'public function pitIterator(int $pageSize = 500, string $keepAlive = \'1m\'): Generator',
            'public function pitIterator(int $pageSize = 500, string $keepAlive = \'1m\', bool $strict = false): Generator',
        ];
        $reviewed[$builder . '::clearIndexCacheIn()'] = [
            'public static function clearIndexCacheIn(string $index, Illuminate\Contracts\Cache\Repository $cache): void',
            'public static function clearIndexCacheIn(string $index, Illuminate\Contracts\Cache\Repository $cache, ?object $client = null): void',
        ];
        // 下游子类存在同名方法时需检查签名是否相容。
        $reviewed[$builder . '::metadataCacheStats()'] = [null, 'public static function metadataCacheStats(Lowell\EsQueryBuilder\Contracts\EsClientInterface $client): array'];
        $reviewed[$builder . '::readIteratorPage()'] = [null, 'public function readIteratorPage(?array $after): Lowell\EsQueryBuilder\Pagination\SearchAfterPage'];
        $reviewed[$builder . '::retryCacheInvalidation()'] = [null, 'public static function retryCacheInvalidation(object $client, string $index): bool'];
    }
    if ($major === 7) {
        $reviewed['Client\Elasticsearch7Serializer'] = [
            null, 'final class extends Elasticsearch\Serializers\SmartSerializer implements Elasticsearch\Serializers\SerializerInterface',
        ];
        $reviewed['Client\Elasticsearch7Serializer::deserialize()'] = [null, 'public function deserialize(?string $data, array $headers)'];
    } else {
        // 此处为具体类构造函数，旧子类可沿用自己的构造参数。
        $prefix = 'public function __construct(Elastic\Transport\NodePool\Resurrect\ResurrectInterface $resurrect, int $sniffIntervalSeconds, ?string $username = null, ?string $password = null, bool $sslVerification = true, ?Psr\Http\Client\ClientInterface $httpClient = null, ?Lowell\EsQueryBuilder\Observability\RequestMonitor $monitor = null';
        $reviewed['Client\SniffingNodePool::__construct()'] = [$prefix . ')', $prefix . ', array $options = [], ?Closure $clock = null)'];
    }

    return $reviewed;
};
