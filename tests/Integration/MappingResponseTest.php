<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Tests\Integration;

use Elastic\Elasticsearch\Client as ModernClient;
use Lowell\EsQueryBuilder\Client\EsClientFactory;
use Lowell\EsQueryBuilder\Document\DocumentManager;
use Lowell\EsQueryBuilder\Index\IndexManager;
use Lowell\EsQueryBuilder\Query\QueryBuilder;
use Lowell\EsQueryBuilder\Tests\TestCase;
use Throwable;

final class MappingResponseTest extends TestCase
{
    public function test_wrapped_sdk_preserves_the_original_index_on_404_and_recovers_after_creation(): void
    {
        if (!$this->integrationEnabled()) {
            $this->markTestSkipped('Set ES_INTEGRATION=1 and ES_PASSWORD to run integration tests.');
        }

        // 使用独立客户端，避免修改宿主单例。7.17 仍由 SDK 抛出索引缺失异常。
        $raw = EsClientFactory::fromConfig(config('elasticsearch.client'))->raw();
        if ($raw instanceof ModernClient) {
            $raw->setResponseException(false);
        }
        $client = EsClientFactory::wrap($raw);
        $indices = new IndexManager($client);
        $docs = new DocumentManager($client);
        $original = 'lowell_esqb_test_wrap_' . bin2hex(random_bytes(8));
        $target = $original . '_next';
        $body = [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => ['sku' => ['type' => 'keyword']]],
        ];
        $created = [];
        try {
            $indices->create($original, $body);
            $created[] = $original;
            $docs->create($original, 'a', ['sku' => 'before'], ['refresh' => true]);
            $query = new QueryBuilder($client, $original, ['throw_exceptions' => true]);
            $this->assertNull($query->find('missing'));

            $failure = null;
            try {
                $query->switchIndex($target);
            } catch (Throwable $error) {
                $failure = $error;
            }
            $this->assertSame(404, $failure?->getCode());
            $this->assertSame($original, $query->getCurrentIndex());
            $this->assertSame('before', $query->find('a')?->get('sku'));

            $indices->create($target, $body);
            $created[] = $target;
            $docs->create($target, 'b', ['sku' => 'after'], ['refresh' => true]);
            $query->switchIndex($target)->where('sku', 'after');
            $this->assertStringContainsString('"term":{"sku":"after"}', $query->toDslJson());
            $this->assertSame(['b'], $query->get()->pluck('_id')->all());
            if ($raw instanceof ModernClient) {
                $this->assertFalse($raw->getResponseException());
            }
        } finally {
            foreach ($created as $index) {
                $indices->delete($index);
            }
        }
    }
}
