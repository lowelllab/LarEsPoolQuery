<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use Generator;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use UnexpectedValueException;

/** 将同一索引或别名的文档操作按条数分批提交。 */
final class BulkManager
{
    private const OPTIONS = [
        'refresh', 'routing', 'timeout', 'wait_for_active_shards', 'pipeline', 'require_alias', 'require_physical_index',
    ];
    private const ACTIONS = ['index', 'create', 'update', 'upsert', 'delete'];

    public function __construct(
        private readonly DocumentClientInterface $client,
        private readonly bool|string|null $defaultRefresh = null,
    ) {
    }

    /**
     * 操作按输入顺序提交。仅 index 可省略 id，delete 不带 document。
     * 逐项错误保留在 items 中，继续下一批。参数、传输或响应格式异常则中止并抛出。
     * 各批独立生效，已提交的写入不会回滚。输入按批读取，返回值会保留全部响应项。
     *
     * @param iterable<array{action:string,id?:int|string,document?:array,routing?:string|int}> $operations
     * @return array{errors:bool,items:list<array>,took:int,succeeded:int,failed:int}
     */
    public function execute(string $index, iterable $operations, array $options = [], int $chunkSize = 500): array
    {
        $items = [];
        $took = $failed = 0;
        foreach ($this->executeBatches($index, $operations, $options, $chunkSize) as $batch) {
            $failed += $batch['failed'];
            $took += $batch['took'];
            foreach ($batch['items'] as $item) {
                $items[] = $item;
            }
        }

        return self::summary($items, $took, $failed);
    }

    /**
     * 大批量导入按需消费。开始迭代时才校验并写入，停止迭代不会提交下一批。
     * 每次产出的 items、took 和成功失败数仅针对当前批次。
     * require_physical_index=true 时每批发送前检查物理索引名与 UUID，检查和写入之间仍需避免并发重建。
     *
     * @param iterable<array{action:string,id?:int|string,document?:array,routing?:string|int}> $operations
     * @return Generator<int,array{errors:bool,items:list<array>,took:int,succeeded:int,failed:int}>
     */
    public function executeBatches(string $index, iterable $operations, array $options = [], int $chunkSize = 500): Generator
    {
        WriteGuard::target($index);
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Bulk chunkSize must be positive.');
        }
        $options = WriteGuard::options($options, self::OPTIONS, $this->defaultRefresh);
        $target = PhysicalBulkTarget::fromOptions($this->client, $index, $options);
        unset($options['require_physical_index']);
        $body = $actions = [];

        foreach ($operations as $operation) {
            $actions[] = $this->append($body, $operation);
            // delete 只占一行，其余操作占两行。按操作数切分，保证元数据与文档同批。
            if (count($actions) === $chunkSize) {
                yield $this->submit($index, $options, $body, $actions, $target);
                $body = $actions = [];
            }
        }
        if ($actions !== []) {
            yield $this->submit($index, $options, $body, $actions, $target);
        }
    }

    private function submit(
        string $index,
        array $options,
        array $body,
        array $actions,
        ?PhysicalBulkTarget $target,
    ): array {
        $aliases = $target?->verify();
        $response = WriteCacheInvalidator::submit(
            $this->client,
            $index,
            fn () => $this->client->bulk(['index' => $index, 'body' => $body] + $options),
            ...($aliases ?? []),
        );
        $failed = $this->checkBatch($index, $actions, $response, $aliases);
        return self::summary($response['items'], $response['took'], $failed);
    }

    private static function summary(array $items, int $took, int $failed): array
    {
        return [
            'errors' => $failed > 0,
            'items' => $items,
            'took' => $took,
            'succeeded' => count($items) - $failed,
            'failed' => $failed,
        ];
    }

    /** @param iterable<array{id?:int|string,document:array,routing?:string|int}> $documents */
    public function indexMany(string $index, iterable $documents, array $options = [], int $chunkSize = 500): array
    {
        return $this->execute($index, $this->withAction('index', $documents), $options, $chunkSize);
    }

    /** @param iterable<array{id:int|string,document:array,routing?:string|int}> $documents */
    public function createMany(string $index, iterable $documents, array $options = [], int $chunkSize = 500): array
    {
        return $this->execute($index, $this->withAction('create', $documents), $options, $chunkSize);
    }

    /** @param iterable<array{id:int|string,document:array,routing?:string|int}> $documents */
    public function updateMany(string $index, iterable $documents, array $options = [], int $chunkSize = 500): array
    {
        return $this->execute($index, $this->withAction('update', $documents), $options, $chunkSize);
    }

    /** @param iterable<array{id:int|string,document:array,routing?:string|int}> $documents */
    public function upsertMany(string $index, iterable $documents, array $options = [], int $chunkSize = 500): array
    {
        return $this->execute($index, $this->withAction('upsert', $documents), $options, $chunkSize);
    }

    /** @param iterable<int|string> $ids */
    public function deleteMany(string $index, iterable $ids, array $options = [], int $chunkSize = 500): array
    {
        return $this->execute($index, $this->withAction('delete', $ids), $options, $chunkSize);
    }

    private function withAction(string $action, iterable $rows): iterable
    {
        foreach ($rows as $row) {
            if ($action === 'delete') {
                yield ['action' => $action, 'id' => $row];
                continue;
            }
            if (!is_array($row) || array_key_exists('action', $row)) {
                throw new InvalidArgumentException('A bulk document must be an array without an action key.');
            }
            yield ['action' => $action] + $row;
        }
    }

    private function append(array &$body, mixed $operation): string
    {
        if (!is_array($operation) || !in_array($operation['action'] ?? null, self::ACTIONS, true)) {
            throw new InvalidArgumentException('Expected a bulk index, create, update, upsert or delete operation.');
        }
        $action = $operation['action'];
        if (array_diff(array_keys($operation), ['action', 'id', 'document', 'routing'])) {
            throw new InvalidArgumentException('Unknown bulk operation field. Only action, id, document and routing are allowed.');
        }

        $metadata = [];
        if ($action !== 'index' || array_key_exists('id', $operation)) {
            $id = $operation['id'] ?? null;
            if (!is_string($id) && !is_int($id)) {
                throw new InvalidArgumentException('A bulk document id must be a string or integer.');
            }
            $metadata['_id'] = WriteGuard::id($id);
        }
        if (array_key_exists('routing', $operation)) {
            $options = WriteGuard::options(['routing' => $operation['routing']], ['routing']);
            $metadata['routing'] = (string) $options['routing'];
        }

        if ($action === 'delete') {
            if (array_key_exists('document', $operation)) {
                throw new InvalidArgumentException('A bulk delete cannot contain a document.');
            }
            $body[] = ['delete' => $metadata];
            return 'delete';
        }

        $document = $operation['document'] ?? null;
        if (!is_array($document)) {
            throw new InvalidArgumentException('A bulk document must be an array.');
        }
        WriteGuard::document($document);
        $verb = $action === 'upsert' ? 'update' : $action;
        // 索引名只在请求路径中指定。自动生成 ID 时元数据需编码为 {}。
        $body[] = [$verb => $metadata ?: new \stdClass()];
        $body[] = match ($action) {
            'update' => ['doc' => $document],
            'upsert' => ['doc' => $document, 'doc_as_upsert' => true],
            default => $document,
        };
        return $verb;
    }

    /**
     * 每批立即失效缓存，即使后续批次中断也不会遗漏已写入的数据。
     * @param list<string>|null $aliases 已核验物理索引的别名。null 表示允许通过别名写入。
     */
    private function checkBatch(string $index, array $actions, array $response, ?array $aliases): int
    {
        $written = [];
        $failed = 0;
        try {
            $items = $response['items'] ?? null;
            if (!is_bool($response['errors'] ?? null) || !is_int($response['took'] ?? null)
                || !is_array($items) || !array_is_list($items) || count($items) !== count($actions)) {
                throw new UnexpectedValueException('Incomplete Elasticsearch bulk response.');
            }
            foreach ($items as $i => $item) {
                $action = $actions[$i];
                $detail = is_array($item) ? ($item[$action] ?? null) : null;
                if (!is_array($detail) || count($item) !== 1 || !is_int($detail['status'] ?? null)) {
                    throw new UnexpectedValueException("Invalid Elasticsearch bulk response for {$action} at offset {$i}.");
                }
                // 删除不存在的文档可以返回 status=404 但无 error，顶层 errors 也可能为 false。
                if (isset($detail['error']) || $detail['status'] < 200 || $detail['status'] >= 300) {
                    ++$failed;
                    continue;
                }
                if (!is_string($detail['_index'] ?? null) || $detail['_index'] === '' || !isset($detail['_id'])) {
                    throw new UnexpectedValueException("Missing bulk document metadata at offset {$i}.");
                }
                $written[] = $detail['_index'];
            }
            if ($response['errors'] && !$failed) {
                throw new UnexpectedValueException('Elasticsearch reported bulk errors without a failed item.');
            }
            // 处理完整批次后再报错，保证所有成功项实际写入的索引都能失效。
            if ($aliases !== null && array_diff($written, [$index])) {
                throw new UnexpectedValueException('Bulk wrote to a different physical index. Check the results before retrying.');
            }
        } catch (UnexpectedValueException $e) {
            // 不完整的响应可能缺少已写入的物理索引，尽量通过别名补全。
            WriteCacheInvalidator::invalidateResolved($this->client, $index, ...$written, ...($aliases ?? []));
            throw $e;
        }
        if ($written !== []) {
            WriteCacheInvalidator::invalidateFor($this->client, $index, ...$written, ...($aliases ?? []));
        }
        return $failed;
    }
}
