<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Observability\Telemetry;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Throwable;

final class QuerySemanticsTest extends TestCase
{
    private EsClientInterface $client;
    private IndexManager $indices;
    private string $index;
    private array $created = [];
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }
        $this->client = $this->app->make(EsClientInterface::class);
        $this->indices = $this->app->make(IndexManager::class);
        Telemetry::register($this->client, ['observer' => function (array $event): void {
            if ($event['type'] === 'request') {
                $this->requests[] = $event['operation'];
            }
        }]);
        $this->index = 'lowell_esqb_test_semantics_' . bin2hex(random_bytes(6));
        $this->createIndex($this->index);
    }

    private function createIndex(string $index): void
    {
        $this->indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'num' => ['type' => 'integer'], 'cost' => ['type' => 'integer'],
                'tenant' => ['type' => 'keyword'], 'active' => ['type' => 'boolean'],
                'title' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']]],
                'profile' => ['properties' => ['name' => ['type' => 'keyword'], 'age' => ['type' => 'integer']]],
                'items' => ['type' => 'nested', 'properties' => ['sku' => ['type' => 'keyword']]],
            ]],
        ]);
        $this->created[] = $index;
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse($this->created) as $index) {
                $this->indices->delete($index);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function indexDocuments(): void
    {
        $rows = [];
        foreach (['a' => 1, 'b' => 2, 'c' => 3] as $id => $num) {
            $rows[] = ['id' => $id, 'document' => [
                'num' => $num, 'cost' => 100 * $num, 'tenant' => $num === 1 ? 'A' : 'B',
                'profile' => ['name' => strtoupper($id), 'age' => 20 + $num],
                'items' => [['sku' => $id . '1'], ['sku' => $id . '2']],
            ]];
        }
        $this->app->make(BulkManager::class)->indexMany($this->index, $rows, ['refresh' => true]);
    }

    public function test_adding_a_filter_does_not_expand_the_original_scope(): void
    {
        $this->indexDocuments();
        $query = new class($this->client, $this->index) extends QueryBuilder {
            public bool $scoped = false;

            protected function buildParams(bool $count = false): array
            {
                $params = parent::buildParams($count);
                if ($this->scoped) {
                    $params['body']['query']['bool']['filter'][] = ['range' => ['cost' => ['gte' => 1]]];
                }
                return $params;
            }
        };
        $conditions = static fn ($q) => $q->orWhere('tenant', 'A')->where('num', 'term', 3, 'must_not');
        $conditions($query)->orderBy('num');
        $this->assertSame(['a'], $query->get()->pluck('_id')->all());
        $query->scoped = true;
        foreach ([$query, $query->newQuery()->where($conditions)] as $builder) {
            $this->assertSame(['a'], $builder->get()->pluck('_id')->all());
            $this->assertSame(1, $builder->count());
            $this->assertNull($builder->find('b'));
            $page = $builder->paginate(3, 1);
            $this->assertSame(1, $page->total());
            $this->assertSame(['a'], array_column($page->items(), '_id'));
            $this->assertEquals(100, $builder->aggregate('sum', 'cost', 'amount')->first()['amount']['value']);
        }
        $this->assertSame(['a', 'b'], $query->minimumShouldMatch(0)->get()->pluck('_id')->all());
        $this->assertSame(['a'], $query->minimumShouldMatch(1)->get()->pluck('_id')->all());
    }

    public function test_projected_paths_agree_across_real_get_search_cache_pages_and_pit(): void
    {
        $this->indexDocuments();
        $query = (new QueryBuilder($this->client, $this->index))->select('profile.name as person', 'profile.age');
        $doc = $query->find('a')->all();
        $this->assertSame('A', $doc['person']);
        $this->assertSame(['age' => 21], $doc['profile']);
        $query->withCache()->orderBy('num');
        $rows = $query->get();
        $this->assertSame(['A', 'B', 'C'], $rows->pluck('person')->all());
        $this->assertSame($rows->all(), $query->get()->all());
        $this->assertSame(['B'], array_column($query->paginate(1, 2)->items(), 'person'));
        $this->assertSame(['A', 'B', 'C'], array_column(iterator_to_array($query->pitIterator(2)), 'person'));
        $this->assertSame(['person' => 'B', '_id' => 'b'], $query->find('b', ['profile.name as person'])->all());
        $this->assertSame(['codes' => ['a1', 'a2'], '_id' => 'a'], $query->find('a', ['items.sku as codes'])->all());
    }

    public function test_mapping_recovery_after_a_missing_index_is_created(): void
    {
        $missing = $this->index . '_later';
        $strict = new QueryBuilder($this->client, $this->index, ['throw_exceptions' => true]);
        try {
            $strict->switchIndex($missing);
            $status = null;
        } catch (Throwable $error) {
            $status = $error->getCode();
        }
        $this->assertSame(404, $status);
        $this->assertSame($this->index, $strict->getCurrentIndex());
        $this->assertStringContainsString('title.keyword', $strict->where('title', 'like', 'Red%')->toDslJson());

        $config = ['throw_exceptions' => false];
        $switched = (new QueryBuilder($this->client, $this->index, $config))->switchIndex($missing);
        $initial = new QueryBuilder($this->client, $missing, $config);
        $this->assertSame($missing, $switched->getCurrentIndex());
        $this->requests = [];
        try {
            $switched->whereBetween('cost', [null, null]);
            $this->fail('An invalid range should fail before retrying the mapping.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->requests);
        }
        $this->createIndex($missing);
        $this->app->make(DocumentManager::class)->index($missing, 'fox', ['title' => 'Red Fox'], ['refresh' => true]);

        $switched->where('title', 'like', 'Red%');
        $initial->switchIndex($missing)->where('title', 'like', 'Red%');
        $fresh = (new QueryBuilder($this->client, $missing))->where('title', 'like', 'Red%');
        foreach ([$switched, $initial, $fresh] as $builder) {
            $this->assertStringContainsString('title.keyword', $builder->toDslJson());
            $this->assertSame($fresh->toDslJson(), $builder->toDslJson());
            $this->assertSame(['fox'], $builder->get()->pluck('_id')->all());
        }
    }

    public function test_null_operands_and_conflicting_write_options_never_reach_the_cluster(): void
    {
        $docs = $this->app->make(DocumentManager::class);
        $write = $docs->index($this->index, 'a', ['cost' => 0, 'active' => false, 'tenant' => '0'], ['refresh' => true]);
        $cas = ['if_seq_no' => $write['_seq_no'], 'if_primary_term' => $write['_primary_term']];
        $query = new QueryBuilder($this->client, $this->index);
        $this->assertNotEmpty($this->requests);
        $this->requests = [];
        foreach ([
            fn () => $query->whereBetween('cost', [null, null])->get(),
            fn () => $query->where('cost', '>=', null)->get(),
            fn () => $query->where('tenant', 'not like', null)->get(),
            fn () => $docs->update($this->index, 'a', ['cost' => 1], $cas + ['retry_on_conflict' => 1]),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('Unsafe input must be rejected.');
            } catch (InvalidArgumentException) {
                $this->assertSame([], $this->requests);
            }
        }
        $query->whereBetween('cost', [0, 0])->where('active', false)->where('tenant', '0')->whereNull('title');
        $this->assertSame(['a'], $query->get()->pluck('_id')->all());
        $updated = $docs->update($this->index, 'a', ['cost' => 2], $cas + ['retry_on_conflict' => 0]);
        $this->assertSame('updated', $updated['result']);
        $this->assertSame(2, $docs->get($this->index, 'a')['_source']['cost']);
    }
}
