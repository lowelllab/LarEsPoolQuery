<?php

namespace Lowell\EsQueryBuilder\Providers;

use Illuminate\Support\ServiceProvider;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;

class EsQueryBuilderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/elasticsearch.php', 'elasticsearch');
        $this->mergeConfigFrom(__DIR__ . '/../../config/es-fields.php', 'es-fields');

        $this->app->singleton(EsClientInterface::class, function ($app) {
            $config = $app['config']->get('elasticsearch.client', []);
            return EsClientFactory::fromConfig($config);
        });

        $this->app->bind(EsQueryBuilderIntegrated::class, function ($app) {
            $index = self::resolveIndexName(
                (string) $app['config']->get('elasticsearch.default_index', 'products'),
                (string) $app['config']->get('elasticsearch.prefix', '')
            );
            $builderConfig = $app['config']->get('elasticsearch.query_builder', []);
            return new EsQueryBuilderIntegrated(
                $app->make(EsClientInterface::class),
                $index,
                $builderConfig
            );
        });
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
