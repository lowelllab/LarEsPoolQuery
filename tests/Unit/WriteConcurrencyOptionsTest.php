<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Contracts\IndexClientInterface;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class WriteConcurrencyOptionsTest extends TestCase
{
    #[TestWith(['eventual', ['if_seq_no' => 0, 'if_primary_term' => 1, 'retry_on_conflict' => 1]])]
    #[TestWith(['searchable', ['retry_on_conflict' => 3, 'if_primary_term' => 2, 'if_seq_no' => 42]])]
    public function test_conditional_update_with_retries_sends_no_request_and_keeps_cache_versions(
        string $visibility,
        array $options,
    ): void {
        $this->seedIndexVersions('catalog');
        $client = $this->createMockForIntersectionOfInterfaces([DocumentClientInterface::class, IndexClientInterface::class]);
        $client->expects($this->never())->method($this->anything());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('retry_on_conflict');
        try {
            (new DocumentManager($client, visibility: $visibility))->update('catalog', 1, ['stock' => 2], $options);
        } finally {
            $this->assertSame(0, Cache::get('es_index_cache_version:catalog'));
            $this->assertFalse(Cache::has('es_mapping_cache_version:catalog'));
        }
    }

    #[TestWith(['update', ['if_seq_no' => 0, 'if_primary_term' => 1, 'retry_on_conflict' => 0]])]
    #[TestWith(['update', ['if_seq_no' => 12, 'if_primary_term' => 2]])]
    #[TestWith(['update', ['retry_on_conflict' => 2]])]
    #[TestWith(['upsert', ['retry_on_conflict' => 2]])]
    public function test_legal_concurrency_options_reach_es_unchanged(string $method, array $options): void
    {
        $client = $this->createMock(DocumentClientInterface::class);
        $body = ['doc' => ['stock' => 2]];
        if ($method === 'upsert') {
            $body['doc_as_upsert'] = true;
        }
        $client->expects($this->once())->method('update')
            ->with(['index' => 'catalog', 'id' => '1', 'body' => $body] + $options)
            ->willReturn(['_index' => 'catalog', 'result' => 'updated']);
        (new DocumentManager($client))->$method('catalog', 1, ['stock' => 2], $options);
    }
}
