<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class MappingRecoveryTest extends TestCase
{
    private function client(): FakeEsClient
    {
        return new class extends FakeEsClient {
            public bool $unavailable = true;
            public array $attempts = [];
            public string $cluster = 'original';

            public function info(): array
            {
                return parent::info() + ['cluster_uuid' => $this->cluster];
            }

            public function getMapping(array $params): array
            {
                $index = $params['index'];
                $this->attempts[] = $index;
                if ($index === 'invalid') {
                    throw new InvalidArgumentException('Invalid mapping target.');
                }
                $keyword = $index === 'source' && $this->cluster === 'original';
                if (!$keyword && $this->unavailable) {
                    throw new RuntimeException('Mapping unavailable.');
                }
                $title = $keyword ? ['type' => 'keyword'] : [
                    'type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword']],
                ];
                return [$index => ['mappings' => ['properties' => ['title' => $title]]]];
            }
        };
    }

    public function test_strict_constructor_propagates_mapping_failure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Mapping unavailable.');
        new QueryBuilder($this->client(), 'target', ['throw_exceptions' => true]);
    }

    public function test_strict_failed_switch_preserves_the_target_clauses_and_mapping(): void
    {
        $client = $this->client();
        $query = (new QueryBuilder($client, 'source', ['throw_exceptions' => true]))->where('title', 'A');
        $before = $query->toDslJson();
        try {
            $query->useAlias('target');
            $this->fail('A strict switch must propagate the mapping failure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Mapping unavailable.', $error->getMessage());
        }
        $this->assertSame('source', $query->getCurrentIndex());
        $this->assertSame($before, $query->toDslJson());
        $this->assertStringContainsString('"term":{"title":"B"}', $query->where('title', 'B')->toDslJson());
        $client->unavailable = false;
        $query->switchIndex('target')->where('title', 'C');
        $this->assertStringContainsString('"match":{"title":"C"}', $query->toDslJson());
        $this->assertSame(['source', 'target', 'target'], $client->attempts);
    }

    public function test_invalid_mapping_input_is_never_swallowed_even_during_fallback(): void
    {
        $query = new QueryBuilder($this->client(), 'source', ['throw_exceptions' => false]);
        try {
            $query->from('invalid');
            $this->fail('Invalid mapping input must fail before switching.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Invalid mapping target.', $error->getMessage());
        }
        $this->assertSame('source', $query->getCurrentIndex());
    }

    #[TestWith(['switchIndex'])]
    #[TestWith(['useAlias'])]
    #[TestWith(['from'])]
    public function test_same_target_retries_after_degraded_switch_and_stops_after_success(string $method): void
    {
        $client = $this->client();
        $query = new QueryBuilder($client, 'source', ['throw_exceptions' => false]);
        $query->switchIndex('target');
        $this->assertSame('target', $query->getCurrentIndex());
        $client->unavailable = false;
        $this->assertSame($query, $query->$method('target'));
        $this->assertSame(['source', 'target', 'target'], $client->attempts);
        $query->switchIndex('target')->where('title', 'like', 'Red%')->where('title', 'Blue');
        $this->assertStringContainsString('"wildcard":{"title.keyword":"Red*"}', $query->toDslJson());
        $this->assertStringContainsString('"match":{"title":"Blue"}', $query->toDslJson());
        $this->assertSame(['source', 'target', 'target'], $client->attempts);
    }

    public function test_failed_inference_never_adds_a_clause_and_closures_recover_the_parent_once(): void
    {
        $client = $this->client();
        $query = (new QueryBuilder($client, 'source', ['throw_exceptions' => false]))
            ->switchIndex('target')->whereNotNull('id');
        $before = $query->toDslJson();
        try {
            $query->where('title', 'A');
            $this->fail('Unknown mappings must not silently change equality semantics.');
        } catch (RuntimeException $error) {
            $this->assertSame('Mapping unavailable.', $error->getMessage());
        }
        $this->assertSame($before, $query->toDslJson());
        $this->assertSame(['source', 'target', 'target'], $client->attempts);
        $client->unavailable = false;
        $query->where(fn ($group) => $group->where('title', 'like', 'Red%'))->where('title', 'B');
        $this->assertStringContainsString('"wildcard":{"title.keyword":"Red*"}', $query->toDslJson());
        $this->assertSame(['source', 'target', 'target', 'target'], $client->attempts);
    }

    public function test_initial_failure_can_recover_via_another_builders_shared_mapping(): void
    {
        $client = $this->client();
        $query = new QueryBuilder($client, 'target', ['throw_exceptions' => false]);
        $client->unavailable = false;
        $query->newQuery()->where('title', 'A');
        $query->where('title', 'B')->switchIndex('target');
        $this->assertStringContainsString('"match":{"title":"B"}', $query->toDslJson());
        $this->assertSame(['target', 'target'], $client->attempts);
    }

    public function test_explicit_operators_do_not_need_a_mapping_retry(): void
    {
        $client = $this->client();
        $query = new QueryBuilder($client, 'target', ['throw_exceptions' => false]);
        $query->where('tenant', 'term', 'A')->whereBetween('cost', [0, 1]);
        $before = $query->toDslJson();
        foreach ([
            fn () => $query->whereBetween('cost', [null, null]),
            fn () => $query->where('cost', '>=', null),
            fn () => $query->where('title', 'not like', null),
            fn () => $query->whereIn('tenant', []),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('The mapping error must not mask an invalid condition.');
            } catch (InvalidArgumentException) {
                $this->assertSame($before, $query->toDslJson());
            }
        }
        $this->assertSame(['target'], $client->attempts);
        $client->unavailable = false;
        $query->where('title', 'like', 'Red%');
        $this->assertStringContainsString('title.keyword', $query->toDslJson());
        $this->assertSame(['target', 'target'], $client->attempts);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_explicit_mapping_does_not_retry_or_get_replaced_after_cache_invalidation(bool $skip): void
    {
        $client = $this->client();
        $query = new QueryBuilder($client, 'target', ['skip_bootstrap' => $skip, 'throw_exceptions' => false]);
        $query->loadFieldMapping(['target' => ['mappings' => ['properties' => ['title' => ['type' => 'keyword']]]]]);
        QueryBuilder::clearMappingCache('target');
        $query->switchIndex('target')->where('title', 'X');
        $this->assertStringContainsString('"term":{"title":"X"}', $query->toDslJson());
        $this->assertSame($skip ? [] : ['target'], $client->attempts);
    }

    public function test_health_check_can_recover_an_interrupted_cluster_change(): void
    {
        $client = $this->client();
        $query = new QueryBuilder($client, 'source', ['throw_exceptions' => false]);
        $client->cluster = 'replacement';
        $this->assertTrue($query->checkESHealth());
        $client->unavailable = false;
        $this->assertTrue($query->checkESHealth());
        $this->assertSame(['source', 'source', 'source'], $client->attempts);
        $this->assertStringContainsString('"match":{"title":"X"}', $query->where('title', 'X')->toDslJson());
    }

    public function test_failed_refresh_after_invalidation_retries_on_the_same_target(): void
    {
        $client = $this->client();
        $client->unavailable = false;
        $query = new QueryBuilder($client, 'target');
        QueryBuilder::clearMappingCache('target');
        $client->unavailable = true;
        try {
            $query->where('title', 'A');
            $this->fail('Stale field rules cannot be reused after invalidation.');
        } catch (RuntimeException $error) {
            $this->assertSame('Mapping unavailable.', $error->getMessage());
        }
        $client->unavailable = false;
        $query->switchIndex('target');
        $this->assertSame(['target', 'target', 'target'], $client->attempts);
        $this->assertStringContainsString('"match":{"title":"B"}', $query->where('title', 'B')->toDslJson());
    }

    public function test_cache_dependency_checks_do_not_overwrite_manual_field_rules(): void
    {
        $client = $this->client();
        $query = (new QueryBuilder($client, 'target', ['throw_exceptions' => false]))->withCache();
        $query->loadFieldMapping(['target' => ['mappings' => ['properties' => ['title' => ['type' => 'keyword']]]]]);
        $query->get();
        $this->assertStringContainsString('"term":{"title":"A"}', $query->newQuery()->where('title', 'A')->toDslJson());
        $client->unavailable = false;
        $query->get();
        $query->get();
        $this->assertStringContainsString('"term":{"title":"B"}', $query->where('title', 'B')->toDslJson());
        $this->assertSame(['target', 'target', 'target'], $client->attempts);
        $this->assertCount(2, array_keys(array_column($client->calls, 'method'), 'search', true));
    }

    public function test_uncertain_mapping_bypasses_cache_until_the_target_recovers(): void
    {
        $client = $this->client();
        $query = (new QueryBuilder($client, 'target', ['throw_exceptions' => false]))->withCache();
        $query->get();
        $query->get();
        $client->unavailable = false;
        $query->get();
        $query->get();
        $this->assertSame(['target', 'target', 'target', 'target'], $client->attempts);
        $this->assertCount(3, array_keys(array_column($client->calls, 'method'), 'search', true));
    }
}
