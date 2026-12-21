<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Index\AliasManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class AliasManagerTest extends TestCase
{
    public function test_alias_lookup_can_be_scoped_to_an_index_and_returns_sorted_index_names(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('aliasExists')->willReturnMap([
            [['name' => 'catalog', 'index' => 'v1'], true],
            [['name' => 'catalog'], true],
            [['name' => 'missing'], false],
        ]);
        $client->expects($this->once())->method('getAlias')->with(['name' => 'catalog'])->willReturn([
            'v2' => ['aliases' => ['catalog' => []]],
            'v1' => ['aliases' => ['catalog' => []]],
        ]);
        $manager = new AliasManager($client);
        $this->assertTrue($manager->exists('catalog', 'v1'));
        $this->assertSame(['v1', 'v2'], $manager->indexesFor('catalog'));
        $this->assertSame([], $manager->indexesFor('missing'));
    }

    public function test_first_switch_only_adds_the_new_binding(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->once())->method('aliasExists')->with(['name' => 'catalog'])->willReturn(false);
        $client->expects($this->never())->method('getAlias');
        $client->expects($this->once())->method('updateAliases')->with(['body' => ['actions' => [
            ['add' => ['index' => 'v1', 'alias' => 'catalog', 'is_write_index' => true]],
        ]]])->willReturn(['acknowledged' => true]);

        $result = (new AliasManager($client))->switchTo('catalog', 'v1', ['is_write_index' => 'true']);
        $this->assertSame(['acknowledged' => true], $result);
    }

    public function test_switch_uses_one_strict_update_and_preserves_filter_and_routing(): void
    {
        $this->seedIndexVersions('catalog', 'v1', 'v2', 'v3');
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('aliasExists')->willReturn(true);
        $filter = ['term' => ['tenant' => 7]];
        $options = ['filter' => $filter, 'index_routing' => '7', 'search_routing' => '7'];
        $client->method('getAlias')->willReturn([
            'v1' => ['aliases' => ['catalog' => $options + ['is_write_index' => false]]],
            'v2' => ['aliases' => ['catalog' => $options + ['is_write_index' => true]]],
        ]);
        $client->expects($this->once())->method('updateAliases')->with(['body' => ['actions' => [
            ['remove' => ['index' => 'v1', 'alias' => 'catalog', 'must_exist' => true]],
            ['remove' => ['index' => 'v2', 'alias' => 'catalog', 'must_exist' => true]],
            ['add' => ['index' => 'v3', 'alias' => 'catalog', 'is_write_index' => true] + $options],
        ]]])->willReturn(['acknowledged' => true]);

        (new AliasManager($client))->switchTo('catalog', 'v3', ['is_write_index' => true]);
        foreach (['catalog', 'v1', 'v2', 'v3'] as $target) {
            $this->assertSame(1, Cache::get('es_index_cache_version:' . $target));
        }
    }

    public function test_switch_rejects_conflicting_filters_without_an_explicit_replacement(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('aliasExists')->willReturn(true);
        $client->method('getAlias')->willReturn([
            'v1' => ['aliases' => ['catalog' => ['filter' => ['term' => ['tenant' => 7]]]]],
            'v2' => ['aliases' => ['catalog' => []]],
        ]);
        $client->expects($this->never())->method('updateAliases');
        $this->expectException(InvalidArgumentException::class);
        (new AliasManager($client))->switchTo('catalog', 'v3');
    }

    #[TestWith(['{"match_all":{}}'])]
    #[TestWith(['{"bool":{"must":[{"match_all":{}},{"bool":{}}],"must_not":{"match_none":{}},"should":[]}}'])]
    #[TestWith(['{"nested":{"path":"items","query":{"constant_score":{"filter":{"match_all":{}}}}}}'])]
    #[TestWith(['{"bool":{"filter":[{"terms":{"match_all":[]}},{"terms":{"bool":[]}}],"must_not":[]}}'])]
    #[TestWith(['{"function_score":{"functions":[{"filter":{"match_all":{}},"weight":1}]}}'])]
    #[TestWith(['{"script_score":{"query":{"match_all":{}},"script":{"source":"1","params":{"bool":[]}}}}'])]
    public function test_switch_restores_query_objects_without_converting_empty_lists(string $json): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('aliasExists')->willReturn(true);
        // 官方 SDK 将 JSON 的空对象、空列表都解码为 PHP 空数组。
        $options = ['filter' => json_decode($json, true, 512, JSON_THROW_ON_ERROR), 'search_routing' => 'a'];
        $client->method('getAlias')->willReturn([
            'v1' => ['aliases' => ['catalog' => $options]],
            'v2' => ['aliases' => ['catalog' => $options]],
        ]);
        $client->expects($this->once())->method('updateAliases')->willReturnCallback(function ($params) use ($json) {
            $add = $params['body']['actions'][2]['add'];
            $this->assertSame($json, json_encode($add['filter'], JSON_THROW_ON_ERROR));
            $this->assertSame('a', $add['search_routing']);
            return ['acknowledged' => true];
        });

        (new AliasManager($client))->switchTo('catalog', 'v3');
    }

    public function test_lookup_failures_are_not_mistaken_for_an_unbound_alias(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('aliasExists')->willReturn(true);
        $client->method('getAlias')->willThrowException(new RuntimeException('Forbidden', 403));
        $client->expects($this->never())->method('updateAliases');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(403);
        (new AliasManager($client))->switchTo('catalog', 'v2');
    }

    public function test_switch_refuses_incomplete_alias_metadata(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('aliasExists')->willReturn(true);
        $client->method('getAlias')->willReturn(['v1' => ['aliases' => ['unrelated' => []]]]);
        $client->expects($this->never())->method('updateAliases');
        $this->expectException(UnexpectedValueException::class);
        (new AliasManager($client))->switchTo('catalog', 'v2');
    }

    public function test_remove_never_deletes_the_index(): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->never())->method('deleteIndex');
        $client->expects($this->once())->method('updateAliases')->with(['body' => ['actions' => [
            ['remove' => ['index' => 'v1', 'alias' => 'catalog', 'must_exist' => true]],
        ]]])->willReturn(['acknowledged' => true]);
        (new AliasManager($client))->remove('catalog', 'v1');
    }

    #[TestWith([['alias' => 'other']])]
    #[TestWith([['index' => 'other']])]
    #[TestWith([['indices' => ['other']]])]
    #[TestWith([['is_hidden' => 'unknown']])]
    #[TestWith([['is_write_index' => '']])]
    #[TestWith([['filter' => []]])]
    public function test_options_cannot_redirect_alias_operations_or_remove_filters(array $options): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->never())->method('updateAliases');
        $this->expectException(InvalidArgumentException::class);
        (new AliasManager($client))->add('catalog', 'v1', $options);
    }

    #[TestWith([['remove_index' => ['index' => 'v1']]])]
    #[TestWith([['remove' => ['index' => '*', 'alias' => 'catalog']]])]
    #[TestWith([['remove' => ['index' => 'v1', 'alias' => '_all']]])]
    #[TestWith([['remove' => ['index' => 'v1', 'alias' => 'catalog', 'must_exist' => false]]])]
    #[TestWith([['add' => ['index' => 'v1', 'alias' => 'catalog'], 'remove_index' => ['index' => 'v2']]])]
    public function test_rejects_the_entire_batch_if_any_action_is_unsafe(array $unsafe): void
    {
        $client = $this->createMock(IndexClientInterface::class);
        $client->expects($this->never())->method('updateAliases');
        $this->expectException(InvalidArgumentException::class);
        (new AliasManager($client))->update([['add' => ['index' => 'v3', 'alias' => 'catalog']], $unsafe]);
    }

    #[TestWith([['acknowledged' => true, 'errors' => true]])]
    #[TestWith([['acknowledged' => false]])]
    public function test_failed_or_unacknowledged_actions_invalidate_caches_before_reporting_failure(array $response): void
    {
        $this->seedIndexVersions('catalog', 'v1');
        $client = $this->createMock(IndexClientInterface::class);
        $client->method('updateAliases')->willReturn($response);
        $this->expectException(RuntimeException::class);
        try {
            (new AliasManager($client))->add('catalog', 'v1');
        } finally {
            $this->assertSame(1, Cache::get('es_index_cache_version:catalog'));
            $this->assertSame(1, Cache::get('es_index_cache_version:v1'));
        }
    }
}
