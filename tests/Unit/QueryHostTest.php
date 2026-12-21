<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\EsQueryBuilderIntegrated;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class QueryHostTest extends TestCase
{
    #[TestWith([QueryBuilder::class])]
    #[TestWith([EsQueryBuilderIntegrated::class])]
    public function test_queries_and_child_builders_work_without_a_laravel_application(string $builder): void
    {
        // config() 在 Testbench 中始终存在。脱离宿主后不能读到原应用的配置。
        $this->app['config']->set('elasticsearch.query_builder.skip_bootstrap', true);
        $this->app['config']->set('elasticsearch.features.knn_search', false);
        $app = Facade::getFacadeApplication();
        try {
            Facade::setFacadeApplication(null);
            $client = new class(searchResponse: [
                'hits' => ['hits' => [['_id' => 'a', '_source' => ['name_cn' => '桌子']]]],
            ], countValue: 1) extends FakeEsClient {
                public const VERSION = '8.12.2';
            };
            $query = new $builder($client, 'test_index', ['log_queries' => true]);
            $this->assertTrue($query->getHealth());
            $this->assertTrue($query->capabilities()->supports('knn_search'));
            $this->assertFalse($query->capabilities()->supports('semantic_search'));
            $this->assertSame($builder, $query->newQuery()::class);
            $query->where(function (QueryBuilder $group) use ($builder) {
                $this->assertSame($builder, $group::class);
                $group->where('status', 1);
            })->select('name_cn as label');
            $this->assertSame(1, $query->queryStats()['term_count']);
            $this->assertStringContainsString('"term":{"status":1}', $query->toDslJson());
            $this->assertSame('桌子', $query->get()->first()['label']);
            $this->assertSame('桌子', $query->find('a')->get('label'));
            $this->assertSame(1, $query->count());
            $this->assertSame(['info', 'getMapping', 'search', 'search', 'count'], array_column($client->calls, 'method'));
            $this->assertNull(Facade::getFacadeApplication());
        } finally {
            Facade::setFacadeApplication($app);
        }
    }

    public function test_an_unbooted_container_needs_neither_configuration_nor_log_bindings(): void
    {
        $app = Facade::getFacadeApplication();
        $empty = new Container();
        try {
            Facade::setFacadeApplication($empty);
            $client = new FakeEsClient();
            $query = new QueryBuilder($client, 'test_index', [
                'skip_bootstrap' => 'true',
                'features' => ['knn_search' => 'false'],
                'optimization' => ['enabled' => 'false'],
            ]);
            $child = $query->newQuery()->where('unknown', 'term', 1);
            $this->assertFalse($child->capabilities()->supports('knn_search'));
            $this->assertSame($child->toDslJson(optimized: false), $child->toDslJson());
            $this->assertSame([], $client->calls);
            $this->assertFalse($empty->bound('config'));
            $this->assertFalse($empty->bound('log'));
        } finally {
            Facade::setFacadeApplication($app);
        }
    }

    public function test_explicit_options_override_only_the_requested_laravel_settings(): void
    {
        $this->app['config']->set('elasticsearch.query_builder.skip_bootstrap', true);
        $this->app['config']->set('elasticsearch.features.knn_search', false);
        $this->app['config']->set('elasticsearch.query_builder.optimization.complexity', [
            'max_clauses' => 0, 'mode' => 'throw',
        ]);
        $client = new class extends FakeEsClient {
            public const VERSION = '8.12.2';
        };
        new QueryBuilder($client, 'test_index');
        $this->assertSame([], $client->calls);
        $query = new QueryBuilder($client, 'test_index', [
            'skip_bootstrap' => 'false',
            'features' => ['vector_script_score' => 'false'],
            'optimization' => ['enabled' => false],
        ]);
        $this->assertSame(['info', 'getMapping'], array_column($client->calls, 'method'));
        $this->assertFalse($query->capabilities()->supports('knn_search'));
        $this->assertFalse($query->capabilities()->supports('vector_script_score'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_clauses');
        $query->where('status', 1)->get();
    }
}
