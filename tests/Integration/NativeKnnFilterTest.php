<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Document\BulkManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;

final class NativeKnnFilterTest extends TestCase
{
    public function test_native_knn_and_constant_score_enforce_the_same_filter_and_terms_limits(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD in .env.testing');
        }
        $client = $this->app->make(EsClientInterface::class);
        $indices = $this->app->make(IndexManager::class);
        $index = 'lowell_esqb_test_knn_filter_' . bin2hex(random_bytes(7));
        $properties = ['tenant' => ['type' => 'keyword'], 'color' => ['type' => 'keyword'], 'enabled' => ['type' => 'boolean']];
        // ES 7 只执行 constant_score 对照组，避免向旧集群发送原生 kNN 子查询。
        $variants = ['constant_score'];
        if (version_compare($client->info()['version']['number'], '8.15.0', '>=')) {
            $properties['embedding'] = ['type' => 'dense_vector', 'dims' => 2, 'index' => true, 'similarity' => 'cosine'];
            $variants[] = 'knn';
            $variants[] = 'knn_list';
        }
        $indices->create($index, [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => $properties],
        ]);
        try {
            $rows = [];
            foreach (['blue', 'red', 'yellow', 'blue'] as $i => $color) {
                $doc = ['tenant' => $i === 3 ? 'B' : 'A', 'color' => $color, 'enabled' => $i !== 2];
                if (isset($properties['embedding'])) {
                    $doc['embedding'] = [1.0, 0.1 * $i];
                }
                $rows[] = ['id' => "item-$i", 'document' => $doc];
            }
            $result = $this->app->make(BulkManager::class)->indexMany($index, $rows, ['refresh' => true]);
            $this->assertSame(4, $result['succeeded']);
            foreach ($variants as $variant) {
                $build = static fn (?int $minimum, int $limit) => (new QueryBuilder($client, $index, [
                    'skip_bootstrap' => true,
                    'throw_exceptions' => true,
                    'optimization' => ['complexity' => ['enabled' => true, 'mode' => 'throw', 'max_terms_values' => $limit]],
                ]))->whereDisMax([self::clause($variant, $minimum)]);
                foreach ([null, 1] as $minimum) {
                    try {
                        $build($minimum, 1)->get();
                        $this->fail("Expected rejected $variant filter.");
                    } catch (InvalidArgumentException $error) {
                        $reason = $minimum === null ? 'minimum_should_match' : 'max_terms_values exceeded (2 > 1)';
                        $this->assertStringContainsString($reason, $error->getMessage(), $variant);
                    }
                }
                foreach ([0 => ['item-0', 'item-1'], 1 => ['item-0']] as $minimum => $expected) {
                    $query = $build($minimum, 2);
                    $this->assertSame(2, $query->queryStats()['terms_values'], $variant);
                    $this->assertEqualsCanonicalizing($expected, $query->get()->pluck('_id')->all(), $variant);
                }
            }
        } finally {
            $indices->delete($index);
        }
    }

    private static function clause(string $variant, ?int $minimum): array
    {
        $enabled = ['term' => ['enabled' => true]];
        $bool = [
            'filter' => [['term' => ['tenant' => 'A']]],
            'should' => [['terms' => ['color' => ['blue', 'yellow']]]],
        ];
        if ($minimum !== null) {
            $bool['minimum_should_match'] = $minimum;
        }
        if ($variant === 'knn_list') {
            $filter = [$enabled, ['bool' => $bool]];
        } else {
            $bool['filter'][] = $enabled;
            $filter = ['bool' => $bool];
        }
        return $variant === 'constant_score'
            ? ['constant_score' => ['filter' => $filter]]
            : ['knn' => ['field' => 'embedding', 'query_vector' => [1, 0], 'k' => 4, 'num_candidates' => 5, 'filter' => $filter]];
    }
}
