<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Advanced;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsqlClientInterface;
use Lowell\EsQueryBuilder\Contracts\PointInTimeClientInterface;
use Lowell\EsQueryBuilder\Contracts\SqlClientInterface;

/**
 * 只在首次检查高级能力时读取集群信息。版本门槛和部署开关均须满足。
 * 索引映射、权限、模型可用性仍由 ES 校验，连接故障不会被解释为版本不支持。
 */
final class Capabilities implements CapabilitiesInterface
{
    private array $enabled = ['semantic_search' => false];

    /**
     * @param array<string, bool|string> $features 可以关闭能力，不能跳过版本和客户端检查
     * @param array|null $serverInfo 已从同一客户端获取的 info() 响应
     */
    public function __construct(
        private readonly EsClientInterface $client,
        array $features = [],
        private ?array $serverInfo = null,
    ) {
        foreach ($features as $key => $value) {
            $enabled = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if (!is_string($key) || !EsFeature::tryFrom($key) || $enabled === null || $value === null) {
                throw new InvalidArgumentException("Invalid Elasticsearch feature setting [{$key}].");
            }
            $this->enabled[$key] = $enabled;
        }
    }

    /** @internal 复用同一连接上查询构建器已执行的版本检查。 */
    public function rememberServerInfo(EsClientInterface $client, ?array $info): void
    {
        if ($client === $this->client) {
            $this->serverInfo = $info;
        }
    }

    public function supports(EsFeature|string $feature): bool
    {
        return $this->reason($feature) === null;
    }

    public function assertSupports(EsFeature|string $feature): void
    {
        $reason = $this->reason($feature);
        if ($reason !== null) {
            $name = is_string($feature) ? $feature : $feature->value;
            throw new UnsupportedFeatureException("Unsupported Elasticsearch feature [{$name}]. {$reason}");
        }
    }

    private function reason(EsFeature|string $feature): ?string
    {
        $feature = is_string($feature) ? EsFeature::tryFrom($feature) : $feature;
        if (!$feature) {
            return 'Unknown feature name.';
        }
        if (!($this->enabled[$feature->value] ?? true)
            || ($feature === EsFeature::ESQL_FORK && !($this->enabled['esql'] ?? true))) {
            return 'Disabled by deployment settings. Check elasticsearch.features and the required services.';
        }

        $contract = match ($feature) {
            EsFeature::POINT_IN_TIME => PointInTimeClientInterface::class,
            EsFeature::ES_SQL => SqlClientInterface::class,
            EsFeature::ESQL, EsFeature::ESQL_FORK => EsqlClientInterface::class,
            default => EsClientInterface::class,
        };
        if (!$this->client instanceof $contract) {
            return "The client must implement {$contract}.";
        }

        $version = ($this->serverInfo ??= $this->client->info())['version'] ?? [];
        $flavor = $version['build_flavor'] ?? 'default';
        if ($flavor !== 'default') {
            return 'Version checks require the standard Elasticsearch distribution.';
        }
        $server = self::version($version['number'] ?? null);
        $sdk = self::version(EsClientFactory::sdkVersion($this->client));
        if (!$server || !$sdk) {
            return 'Unable to determine a supported server or SDK version.';
        }
        $min = $feature->minimumVersion();
        if ((int) $server !== (int) $sdk || version_compare($server, $min, '<') || version_compare($sdk, $min, '<')) {
            return "Requires server and SDK >= {$min} with matching major versions. Found ES {$server} and SDK {$sdk}.";
        }
        return null;
    }

    private static function version(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^v?((?:7\.17|[89]\.\d+)\.\d+)(?:[-+][0-9A-Za-z.-]+)?$/D', $value, $parts)) {
            return null;
        }
        return $parts[1];
    }
}
