<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use Lowell\EsQueryBuilder\Advanced\EsFeature;
use Lowell\EsQueryBuilder\Advanced\QueryLanguages;
use Lowell\EsQueryBuilder\Advanced\UnsupportedFeatureException;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsqlClientInterface;
use Lowell\EsQueryBuilder\Contracts\SqlClientInterface;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class QueryLanguagesTest extends TestCase
{
    private EsClientInterface&SqlClientInterface&EsqlClientInterface&MockObject $client;
    private QueryLanguages $languages;

    private function prepareLanguages(?CapabilitiesInterface $capabilities = null): void
    {
        $this->client = $this->createMockForIntersectionOfInterfaces([
            EsClientInterface::class, SqlClientInterface::class, EsqlClientInterface::class,
        ]);
        $this->languages = new QueryLanguages($this->client, $capabilities ?? $this->createStub(CapabilitiesInterface::class));
    }

    public function test_sql_returns_the_first_page_and_transfers_cursor_ownership(): void
    {
        $page = ['columns' => [['name' => 'id']], 'rows' => [[42]], 'cursor' => 'more'];
        $query = 'SELECT id FROM books WHERE price > ?';
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->exactly(2))->method('assertSupports')->with(EsFeature::ES_SQL);
        $this->prepareLanguages($capabilities);
        $this->client->expects($this->once())->method('sqlQuery')->with([
            'format' => 'json', 'body' => ['query' => $query, 'params' => [1], 'fetch_size' => 1000],
        ])->willReturn($page);
        $this->client->expects($this->once())->method('sqlClearCursor')
            ->with(['body' => ['cursor' => 'more']])->willReturn(['succeeded' => true]);

        $result = $this->languages->sql($query, [1]);
        $this->assertSame($page, $result);
        $this->assertSame(['succeeded' => true], $this->languages->closeSqlCursor($result['cursor']));
    }

    public function test_sql_stream_follows_empty_pages_and_repeated_cursors_without_resetting_row_keys(): void
    {
        $query = 'SELECT id, name FROM books WHERE id > ?';
        $requests = [];
        $pages = [
            ['cursor' => 'next', 'rows' => [[1, 'x'], [2, null]]],
            ['cursor' => 'next', 'rows' => []],
            ['rows' => [[3, 'z']]],
        ];
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->once())->method('assertSupports')->with(EsFeature::ES_SQL);
        $this->prepareLanguages($capabilities);
        $this->client->expects($this->exactly(3))->method('sqlQuery')
            ->willReturnCallback(function (array $request) use (&$requests, $pages) {
                $requests[] = $request;
                return $pages[count($requests) - 1];
            });
        $this->client->expects($this->never())->method('sqlClearCursor');

        $rows = $this->languages->sqlRows($query, [0], 2);
        $this->assertSame([], $requests);
        $this->assertSame([[1, 'x'], [2, null], [3, 'z']], iterator_to_array($rows));
        $this->assertSame([
            ['format' => 'json', 'body' => ['query' => $query, 'params' => [0], 'fetch_size' => 2]],
            ['format' => 'json', 'body' => ['cursor' => 'next']],
            ['format' => 'json', 'body' => ['cursor' => 'next']],
        ], $requests);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_sql_empty_page_limit_stops_and_releases_even_a_rotating_cursor(bool $rotate): void
    {
        $this->prepareLanguages();
        $count = 0;
        $this->client->expects($this->exactly(32))->method('sqlQuery')
            ->willReturnCallback(static function () use (&$count, $rotate): array {
                return ['rows' => [], 'cursor' => $rotate ? 'cursor-' . ++$count : 'stuck'];
            });
        $this->client->expects($this->once())->method('sqlClearCursor')
            ->with(['body' => ['cursor' => $rotate ? 'cursor-32' : 'stuck']])
            ->willThrowException(new RuntimeException('cleanup failed'));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('consecutive empty pages');
        $this->languages->sqlRows('SELECT id FROM books')->current();
    }

    public function test_sql_rows_reset_the_empty_page_counter_and_an_empty_last_page_needs_no_cleanup(): void
    {
        $this->prepareLanguages();
        $empty = array_fill(0, 31, ['rows' => [], 'cursor' => 'same']);
        $pages = [...$empty, ['rows' => [[1]], 'cursor' => 'same'], ...$empty, ['rows' => []]];
        $this->client->expects($this->exactly(count($pages)))->method('sqlQuery')->willReturn(...$pages);
        $this->client->expects($this->never())->method('sqlClearCursor');
        $this->assertSame([[1]], iterator_to_array($this->languages->sqlRows('SELECT id FROM books')));
    }

    public function test_abandoning_the_generator_clears_the_latest_cursor_without_reading_ahead(): void
    {
        $this->prepareLanguages();
        $cleared = [];
        $this->client->expects($this->exactly(2))->method('sqlQuery')->willReturn(
            ['cursor' => 'first', 'rows' => [[1]]],
            ['cursor' => 'latest', 'rows' => [[2], [3]]],
        );
        $this->client->expects($this->once())->method('sqlClearCursor')
            ->willReturnCallback(static function (array $request) use (&$cleared): array {
                $cleared[] = $request;
                return ['succeeded' => true];
            });
        $rows = $this->languages->sqlRows('SELECT id FROM books');
        $this->assertSame([1], $rows->current());
        $rows->next();
        $this->assertSame([2], $rows->current());
        $this->assertSame([], $cleared);
        unset($rows);
        $this->assertSame([['body' => ['cursor' => 'latest']]], $cleared);
    }

    #[TestWith([['cursor' => 'next', 'is_partial' => true, 'rows' => [[2]]], 'next'])]
    #[TestWith([['cursor' => false, 'rows' => [[2]]], 'open'])]
    public function test_invalid_next_page_fails_without_yielding_partial_rows(array $page, string $expected): void
    {
        $this->prepareLanguages();
        $this->client->method('sqlQuery')->willReturn(['cursor' => 'open', 'rows' => [[1]]], $page);
        $this->client->expects($this->once())->method('sqlClearCursor')
            ->with(['body' => ['cursor' => $expected]])->willReturn(['succeeded' => true]);
        $rows = $this->languages->sqlRows('SELECT id FROM books');
        $this->assertSame([1], $rows->current());
        $this->expectException(UnexpectedValueException::class);
        $rows->next();
    }

    public function test_failed_cleanup_does_not_hide_a_pagination_error(): void
    {
        $this->prepareLanguages();
        $this->client->expects($this->exactly(2))->method('sqlQuery')
            ->willReturnCallback(static function (array $request): array {
                if (isset($request['body']['cursor'])) {
                    throw new RuntimeException('page failed');
                }
                return ['cursor' => 'open', 'rows' => [[1]]];
            });
        $this->client->expects($this->once())->method('sqlClearCursor')
            ->with(['body' => ['cursor' => 'open']])->willThrowException(new RuntimeException('cleanup failed'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('page failed');
        iterator_to_array($this->languages->sqlRows('SELECT id FROM books'));
    }

    #[TestWith([['is_partial' => true, 'rows' => [[1]]]])]
    #[TestWith([['rows' => [null]]])]
    #[TestWith([[]])]
    public function test_invalid_sql_pages_release_their_cursor(array $page): void
    {
        $this->prepareLanguages();
        $this->client->method('sqlQuery')->willReturn($page + ['cursor' => 'bad-page']);
        $this->client->expects($this->once())->method('sqlClearCursor')
            ->with(['body' => ['cursor' => 'bad-page']])->willReturn(['succeeded' => true]);
        $this->expectException(UnexpectedValueException::class);
        $this->languages->sql('SELECT id FROM books');
    }

    public function test_explicit_cleanup_requires_acknowledgement(): void
    {
        $this->prepareLanguages();
        $this->client->expects($this->once())->method('sqlClearCursor')
            ->with(['body' => ['cursor' => 'expired']])->willReturn(['succeeded' => false]);
        $this->expectException(UnexpectedValueException::class);
        $this->languages->closeSqlCursor('expired');
    }

    public function test_esql_uses_the_common_request_shape_and_returns_all_response_fields(): void
    {
        $result = ['columns' => [['name' => 'x']], 'values' => [[7]], 'took' => 1];
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->once())->method('assertSupports')->with(EsFeature::ESQL);
        $this->prepareLanguages($capabilities);
        $this->client->expects($this->once())->method('esqlQuery')
            ->with(['format' => 'json', 'body' => ['query' => 'ROW x = 7']])->willReturn($result);
        $this->assertSame($result, $this->languages->esql('ROW x = 7'));
    }

    #[TestWith([['is_partial' => true]])]
    #[TestWith([['is_running' => true]])]
    #[TestWith([['_clusters' => ['partial' => 1]]])]
    #[TestWith([['_shards' => ['failed' => 1]]])]
    #[TestWith([['_shards' => ['failures' => [['shard' => 1]]]]])]
    #[TestWith([['values' => null]])]
    public function test_esql_rejects_partial_or_malformed_results(array $response): void
    {
        $this->prepareLanguages();
        $this->client->expects($this->once())->method('esqlQuery')->willReturn($response + ['values' => [[1]]]);
        $this->expectException(UnexpectedValueException::class);
        $this->languages->esql('ROW x = 1');
    }

    public function test_fork_quotes_the_index_and_passes_values_as_parameters(): void
    {
        $this->prepareLanguages();
        $branches = ['WHERE price > ? | LIMIT 2', 'WHERE price <= ? | LIMIT 1'];
        $this->client->expects($this->once())->method('esqlQuery')->with([
            'format' => 'json',
            'body' => [
                'query' => 'FROM "books-v1" | FORK (WHERE price > ? | LIMIT 2) (WHERE price <= ? | LIMIT 1)',
                'params' => [50, 50],
            ],
        ])->willReturn(['values' => [['fork1'], ['fork2']]]);
        $response = $this->languages->esqlFork('books-v1', $branches, [50, 50]);
        $this->assertSame([['fork1'], ['fork2']], $response['values']);
    }

    public function test_fork_requires_its_own_feature_before_dispatching_esql(): void
    {
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->once())->method('assertSupports')
            ->with(EsFeature::ESQL_FORK)->willThrowException(new UnsupportedFeatureException());
        $this->prepareLanguages($capabilities);
        $this->client->expects($this->never())->method('esqlQuery');
        $this->expectException(UnsupportedFeatureException::class);
        $this->languages->esqlFork('books', ['LIMIT 1', 'LIMIT 2']);
    }

    #[TestWith(['sql', [' ']])]
    #[TestWith(['sql', ['SELECT 1', [], 0]])]
    #[TestWith(['closeSqlCursor', ['']])]
    #[TestWith(['esql', ['ROW x = ?', ['x' => 1]]])]
    #[TestWith(['esqlFork', ['books*', ['a', 'b']]])]
    #[TestWith(['esqlFork', ['books"bad', ['a', 'b']]])]
    #[TestWith(['esqlFork', ['books', ['a']]])]
    #[TestWith(['esqlFork', ['books', ['a', ' ']]])]
    #[TestWith(['esqlFork', ['books', ['a', 1]]])]
    #[TestWith(['esqlFork', ['books', ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i']]])]
    public function test_invalid_input_fails_before_capability_detection(string $method, array $arguments): void
    {
        $capabilities = $this->createMock(CapabilitiesInterface::class);
        $capabilities->expects($this->never())->method('assertSupports');
        $this->prepareLanguages($capabilities);
        $this->client->expects($this->never())->method('sqlQuery');
        $this->client->expects($this->never())->method('sqlClearCursor');
        $this->client->expects($this->never())->method('esqlQuery');
        $this->expectException(InvalidArgumentException::class);
        $this->languages->{$method}(...$arguments);
    }

    #[TestWith(['sql', 'SELECT 1', 'SqlClientInterface'])]
    #[TestWith(['esql', 'ROW x = 1', 'EsqlClientInterface'])]
    public function test_query_only_adapters_report_the_missing_interface(string $method, string $query, string $interface): void
    {
        $languages = new QueryLanguages(new FakeEsClient(), $this->createStub(CapabilitiesInterface::class));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($interface);
        $languages->{$method}($query);
    }
}
