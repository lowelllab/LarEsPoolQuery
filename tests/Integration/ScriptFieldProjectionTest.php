<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\IntegrationIndex;
use Lowell\EsQueryBuilder\Tests\TestCase;
use RuntimeException;

final class ScriptFieldProjectionTest extends TestCase
{
    public function test_injected_script_only_appears_when_declared_regardless_of_warmup_order(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        $client = $this->app->make(EsClientInterface::class);
        $name = 'lowell_esqb_test_script_projection_' . bin2hex(random_bytes(6));
        $index = new IntegrationIndex($client, $name);
        try {
            $index->recreate();
            $index->bulkIndex([['id' => 1], ['id' => 2]]);
            $base = new class($client, $name) extends QueryBuilder {
                public const SCRIPT = ['source' => "doc['id'].value * 2"];

                protected function buildParams(bool $count = false): array
                {
                    $params = parent::buildParams($count);
                    if (!$count) {
                        $params['body']['script_fields']['double_id'] = ['script' => self::SCRIPT];
                    }
                    return $params;
                }
            };
            $base->withCache()->cacheStrategy('short')->orderBy('id');
            $visible = (clone $base)->addScriptField('double_id', $base::SCRIPT);
            foreach (['get', 'page', 'cursor', 'full'] as $mode) {
                foreach ([false, true] as $first) {
                    foreach ([$first, !$first, $first, !$first] as $step => $explicit) {
                        $query = clone ($explicit ? $visible : $base);
                        $query->setVersion($mode . (int) $first);
                        // 第一次预热全集，其余只读取第二条，覆盖跨投影切片。
                        $rows = match ($mode) {
                            'get' => $query->take(1)->get()->all(),
                            'page' => $query->paginate(1, 1)->items(),
                            'cursor' => $query->cursorPaginate(1, 1)->items(),
                            'full' => $step === 0 ? $query->cacheFullResult()->take(5)->get()->all()
                                : $query->skip(1)->take(1)->get()->all(),
                        };
                        $ids = $mode === 'full' ? ($step === 0 ? ['1', '2'] : ['2']) : ['1'];
                        $this->assertSame($ids, array_column($rows, '_id'));
                        foreach ($rows as $row) {
                            $expected = $explicit ? ['double_id' => [2 * (int) $row['_id']]] : null;
                            $this->assertSame($expected, $row['_fields'] ?? null);
                        }
                    }
                }
            }

            $token = $base->scrollPaginate(1)->scroll_token;
            request()->merge(['page' => 2, 'scroll_token' => $token]);
            try {
                $visible->scrollPaginate(1);
                $this->fail('A different projection must not resume this Scroll.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('mismatched scroll_token', $error->getMessage());
            }
            $last = $base->scrollPaginate(1)->items()[0];
            $this->assertSame('2', $last['_id']);
            $this->assertArrayNotHasKey('_fields', $last);
        } finally {
            $index->delete();
            QueryBuilder::clearMappingCache($name);
        }
    }
}
