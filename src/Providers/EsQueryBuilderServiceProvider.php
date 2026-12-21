<?php

namespace Lowell\EsQueryBuilder\Providers;

use Illuminate\Support\ServiceProvider;
use Lowell\EsQueryBuilder\Advanced\Capabilities;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Contracts\TelemetryObserver;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use LogicException;

class EsQueryBuilderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/elasticsearch.php', 'elasticsearch');
        $this->mergeConfigFrom(__DIR__ . '/../../config/es-fields.php', 'es-fields');

        $this->app->singleton(EsClientInterface::class, function ($app) {
            $config = $app['config']->get('elasticsearch.client', []);
            if ($app->bound(TelemetryObserver::class) && !isset($config['observability']['observer'])
                && filter_var($config['observability']['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                $config['observability']['observer'] = $app->make(TelemetryObserver::class);
            }
            return EsClientFactory::fromConfig($config);
        });

        $this->app->singletonIf(CapabilitiesInterface::class, function ($app) {
            return new Capabilities(
                $app->make(EsClientInterface::class),
                $app['config']->get('elasticsearch.features', []),
            );
        });

        // 只在解析相应管理器时检查能力，保留仅实现查询接口的自定义客户端。
        foreach ([DocumentClientInterface::class, IndexClientInterface::class] as $contract) {
            $this->app->bindIf($contract, function ($app) use ($contract) {
                $client = $app->make(EsClientInterface::class);
                if (!$client instanceof $contract) {
                    throw new LogicException("The configured client does not implement {$contract}. Bind it separately.");
                }
                return $client;
            });
        }

        $this->app->when([DocumentManager::class, BulkManager::class])
            ->needs('$defaultRefresh')->giveConfig('elasticsearch.write.refresh');
        $this->app->when([DocumentManager::class, BulkManager::class])
            ->needs('$visibility')->giveConfig('elasticsearch.write.visibility', 'eventual');
        $this->app->when(DocumentManager::class)
            ->needs('$defaultByQueryRefresh')->giveConfig('elasticsearch.write.by_query_refresh');

        foreach ([QueryBuilder::class, EsQueryBuilderIntegrated::class] as $builder) {
            $this->app->bind($builder, function ($app) use ($builder) {
                $index = self::resolveIndexName(
                    (string) $app['config']->get('elasticsearch.default_index', 'products'),
                    (string) $app['config']->get('elasticsearch.prefix', '')
                );
                return new $builder(
                    $app->make(EsClientInterface::class),
                    $index,
                    $app['config']->get('elasticsearch.query_builder', []) + [
                        'capabilities' => $app->make(CapabilitiesInterface::class),
                    ]
                );
            });
        }
    }

    /**
     * 应用 elasticsearch.prefix；已带前缀的名字不重复拼接。
     */
    public static function resolveIndexName(string $index, string $prefix): string
    {
        if ($prefix === '' || str_starts_with($index, $prefix)) {
            return $index;
        }
        return $prefix . $index;
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/elasticsearch.php' => config_path('elasticsearch.php'),
                __DIR__ . '/../../config/es-fields.php' => config_path('es-fields.php'),
            ], 'es-query-builder-config');
        }
    }
}
