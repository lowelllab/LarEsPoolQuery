<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Unit;

use Lowell\EsQueryBuilder\Tests\Support\LostResponse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Throwable;

final class WriteRetryTest extends TestCase
{
    #[TestWith(['info'])]
    #[TestWith(['search'])]
    public function test_reads_can_still_retry_on_the_next_connection(string $method): void
    {
        $loss = new LostResponse();
        $client = $loss->client();
        try {
            $method === 'info' ? $client->info() : $client->search(['index' => 'products']);
        } catch (Throwable $failure) {
            $this->assertTrue($loss->dropped, $failure->getMessage());
            $this->assertGreaterThan(1, $loss->attempts);
            return;
        }
        $this->fail('The simulated network failure must reach the caller after read retries.');
    }

    #[TestWith(['index', ['index' => 'products', 'body' => ['id' => 1]]])]
    #[TestWith(['create', ['index' => 'products', 'id' => 1, 'body' => ['id' => 1]]])]
    #[TestWith(['delete', ['index' => 'products', 'id' => 1]])]
    #[TestWith(['update', ['index' => 'products', 'id' => 1, 'body' => ['doc' => ['id' => 1]]]])]
    #[TestWith(['bulk', ['body' => [['delete' => ['_index' => 'products', '_id' => '1']]]]])]
    #[TestWith(['updateByQuery', ['index' => 'products', 'body' => ['query' => ['term' => ['id' => 1]]]]])]
    #[TestWith(['deleteByQuery', ['index' => 'products', 'body' => ['query' => ['term' => ['id' => 1]]]]])]
    #[TestWith(['createIndex', ['index' => 'products']])]
    #[TestWith(['deleteIndex', ['index' => 'products']])]
    #[TestWith(['refreshIndex', ['index' => 'products']])]
    #[TestWith(['putMapping', ['index' => 'products', 'body' => ['properties' => ['id' => ['type' => 'long']]]]])]
    #[TestWith(['putSettings', ['index' => 'products', 'body' => ['number_of_replicas' => 0]]])]
    #[TestWith(['updateAliases', ['body' => ['actions' => [['add' => ['index' => 'products', 'alias' => 'v1']]]]]])]
    #[TestWith(['search', ['index' => 'products', 'scroll' => '1m', 'size' => 10]])]
    #[TestWith(['scroll', ['scroll_id' => 'id', 'scroll' => '1m']])]
    public function test_mutation_is_never_automatically_replayed(string $method, array $params): void
    {
        $loss = new LostResponse();
        $client = $loss->client();
        try {
            $client->$method($params);
        } catch (Throwable $failure) {
            $this->assertTrue($loss->dropped, $failure->getMessage());
            $this->assertSame(1, $loss->attempts);
            $raw = $client->raw();
            $this->assertSame(2, method_exists($raw, 'getTransport')
                ? $raw->getTransport()->getRetries()
                : $raw->transport->retries);
            return;
        }
        $this->fail('Transport errors must reach the caller.');
    }
}
