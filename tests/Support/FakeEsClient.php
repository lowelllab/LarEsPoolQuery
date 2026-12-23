<?php

namespace Lowell\EsQueryBuilder\Tests\Support;

use Lowell\EsQueryBuilder\Contracts\EsClientInterface;

/**
 * In-memory fake client for unit tests that assert generated DSL without a real ES node.
 */
class FakeEsClient implements EsClientInterface
{
    /** @var list<array{method:string,params:array}> */
    public array $calls = [];

    /** @var array<string, mixed> */
    private array $mapping;

    /** @var array<string, mixed> */
    private array $searchResponse;

    /** @var int */
    private int $countValue;

    public function __construct(array $mapping = [], array $searchResponse = [], int $countValue = 0)
    {
        $this->mapping = $mapping ?: [
            'test_index' => [
                'mappings' => [
                    'properties' => [
                        'name_cn' => ['type' => 'text', 'analyzer' => 'ik_smart_pinyin'],
                        'uniqid' => ['type' => 'keyword'],
                        'status' => ['type' => 'integer'],
                        'price' => ['type' => 'float'],
                    ],
                ],
            ],
        ];
        $this->searchResponse = $searchResponse ?: [
            'hits' => [
                'total' => ['value' => 0, 'relation' => 'eq'],
                'hits' => [],
            ],
        ];
        $this->countValue = $countValue;
    }

    public function info(): array
    {
        $this->calls[] = ['method' => 'info', 'params' => []];
        return ['version' => ['number' => '8.12.2']];
    }

    public function search(array $params): array
    {
        $this->calls[] = ['method' => 'search', 'params' => $params];
        return $this->searchResponse;
    }

    public function count(array $params): array
    {
        $this->calls[] = ['method' => 'count', 'params' => $params];
        return ['count' => $this->countValue];
    }

    public function get(array $params): array
    {
        $this->calls[] = ['method' => 'get', 'params' => $params];
        return ['_id' => $params['id'] ?? '1', '_source' => []];
    }

    public function scroll(array $params): array
    {
        $this->calls[] = ['method' => 'scroll', 'params' => $params];
        return $this->searchResponse + ['_scroll_id' => 'scroll-1'];
    }

    public function clearScroll(array $params): array
    {
        $this->calls[] = ['method' => 'clearScroll', 'params' => $params];
        return ['succeeded' => true];
    }

    /** 作为适配器的 SDK 替身时，mapping 通过 indices() 命名空间读取。 */
    public function indices(): self
    {
        return $this;
    }

    public function getMapping(array $params): array
    {
        $this->calls[] = ['method' => 'getMapping', 'params' => $params];
        return $this->mapping;
    }

    public function raw(): object
    {
        return $this;
    }
}
