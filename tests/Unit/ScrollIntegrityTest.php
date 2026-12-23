<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\Support\FakeEsClient;
use Lowell\EsQueryBuilder\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

final class ScrollIntegrityTest extends TestCase
{
    #[TestWith([['value' => 2, 'relation' => null], 'a'])]
    #[TestWith([2, []])]
    #[TestWith([2, false])]
    #[TestWith([2, ''])]
    public function test_invalid_page_cannot_publish_a_scroll_context(mixed $total, mixed $id): void
    {
        $client = new FakeEsClient([], [
            '_scroll_id' => 'latest', 'hits' => ['total' => $total, 'hits' => [['_id' => $id]]],
        ]);
        $query = new QueryBuilder($client, 'items', ['skip_bootstrap' => true, 'throw_exceptions' => false]);
        try {
            $query->scrollPaginate(1);
        } catch (RuntimeException $error) {
            $this->assertInstanceOf(UnexpectedValueException::class, $error->getPrevious());
            $this->assertFalse(session()->has('es_scroll_contexts'));
            $this->assertSame(['search', 'clearScroll'], array_column($client->calls, 'method'));
            $this->assertSame(['scroll_id' => 'latest'], $client->calls[1]['params']);
            return;
        }
        $this->fail('Invalid scroll hit or total accepted.');
    }
}
