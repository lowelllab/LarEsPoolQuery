<?php

namespace Lowell\EsQueryBuilder\Tests;

use Lowell\EsQueryBuilder\Providers\EsQueryBuilderServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        $this->loadEnvTestingFile();
        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [EsQueryBuilderServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('elasticsearch.client.hosts', [
            getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200',
        ]);
        $app['config']->set('elasticsearch.client.username', getenv('ES_USERNAME') ?: null);
        $app['config']->set('elasticsearch.client.password', getenv('ES_PASSWORD') ?: null);
        $app['config']->set('elasticsearch.client.ssl_verification', filter_var(
            getenv('ES_SSL_VERIFICATION') !== false ? getenv('ES_SSL_VERIFICATION') : 'false',
            FILTER_VALIDATE_BOOLEAN
        ));
        $app['config']->set('elasticsearch.default_index', getenv('ES_DEFAULT_INDEX') ?: 'lowell_esqb_test');
        $app['config']->set('elasticsearch.query_builder.cache_enabled', false);
        $app['config']->set('elasticsearch.query_builder.log_queries', false);
    }

    protected function loadEnvTestingFile(): void
    {
        $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env.testing';
        if (!is_file($path)) {
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value, " \t\"'");
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    protected function integrationEnabled(): bool
    {
        return filter_var(getenv('ES_INTEGRATION') ?: '0', FILTER_VALIDATE_BOOLEAN)
            && !empty(getenv('ES_PASSWORD'));
    }
}
