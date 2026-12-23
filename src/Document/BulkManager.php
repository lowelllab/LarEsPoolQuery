<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use Generator;
use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Support\BulkItem;
use Lowell\EsQueryBuilder\Support\WriteEffects;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use UnexpectedValueException;

/** 将同一索引或别名的文档操作按条数和可选的 NDJSON 字节上限分批提交。 */
final class BulkManager
{
    private const OPTIONS = [
        'refresh', 'routing', 'timeout', 'wait_for_active_shards', 'pipeline', 'require_alias', 'require_physical_index',
    ];
    private const ACTIONS = ['index', 'create', 'update', 'upsert', 'delete'];
    private readonly WriteVisibility $visibility;

    public function __construct(
        private readonly DocumentClientInterface $client,
        bool|string|null $defaultRefresh = null,
        string $visibility = 'eventual',
    ) {
        $this->visibility = new WriteVisibility($visibility, $defaultRefresh);
    }

    /**
     * 操作按输入顺序提交。仅 index 可省略 id，delete 不带 document。
     * 逐项错误保留在 items 中，继续下一批。参数、传输或响应格式异常则中止并抛出。
     * 各批独立生效，已提交的写入不会回滚。逐项固定正文后才读取下一项，返回值会保留全部响应项。
     *
     * @param iterable<array{action:string,id?:int|string,document?:array,routing?:string|int}> $operations
     * @return array{errors:bool,items:list<array>,took:int,succeeded:int,failed:int,write_effects?:array,ndjson_bytes?:int,failed_offsets?:list<int>}
     */
    public function execute(string $index, iterable $operations, array $options = [], int $chunkSize = 500): array
    {
        return $this->collect($index, $operations, $options, $chunkSize);
    }

    private function collect(
        string $index, iterable $operations, array $options, int $chunkSize, ?string $action = null,
    ): array
    {
        $items = [];
        $took = $failed = 0;
        $effects = WriteGuard::includeWriteEffects($options) ? new WriteEffects() : null;
        $bytes = isset($options['max_bytes']) ? 0 : null;
        $failures = [];
        foreach ($this->batches($index, $operations, $options, $chunkSize, $action) as $batch) {
            $failed += $batch['failed'];
            $took += $batch['took'];
            $effects?->merge($batch['write_effects']);
            if ($bytes !== null) {
                $bytes += $batch['ndjson_bytes'];
            }
            foreach ($batch['failed_offsets'] ?? [] as $offset) {
                $failures[] = $offset;
            }
            foreach ($batch['items'] as $item) {
                $items[] = $item;
            }
        }

        return self::summary($items, $took, $failed, $effects, $bytes, $failures);
    }

    /**
     * 大批量导入按需消费。开始迭代时才校验并写入，停止迭代不会提交下一批。
     * 每次产出的 items、took 和成功失败数仅针对当前批次。
     * max_bytes 限制未压缩请求体，必要时预读下一项。启用任一扩展时偏移均从整个输入的 0 开始。
     * require_physical_index=true 时每批发送前检查物理索引名与 UUID，检查和写入之间仍需避免并发重建。
     *
     * @param iterable<array{action:string,id?:int|string,document?:array,routing?:string|int}> $operations
     * @return Generator<int,array{errors:bool,items:list<array>,took:int,succeeded:int,failed:int,write_effects?:array,ndjson_bytes?:int,input_offset?:int,failed_offsets?:list<int>}>
     */
    public function executeBatches(string $index, iterable $operations, array $options = [], int $chunkSize = 500): Generator
    {
        return $this->batches($index, $operations, $options, $chunkSize);
    }

    private function batches(
        string $index, iterable $operations, array $options, int $chunkSize, ?string $action = null,
    ): Generator
    {
        WriteGuard::target($index);
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Bulk chunkSize must be positive.');
        }
        $maxBytes = $options['max_bytes'] ?? null;
        if (array_key_exists('max_bytes', $options) && (!is_int($maxBytes) || $maxBytes < 1)) {
            throw new InvalidArgumentException('Bulk max_bytes must be a positive integer.');
        }
        $includeEffects = WriteGuard::includeWriteEffects($options);
        unset($options['max_bytes'], $options['include_write_effects']);
        $options = $this->visibility->options($options, self::OPTIONS);
        $target = PhysicalBulkTarget::fromOptions($this->client, $index, $options);
        unset($options['require_physical_index']);
        $report = $includeEffects || $maxBytes !== null;
        // 只向调用方产出响应，避免额外的生成器在准备下一批时仍持有上一批的正文。
        $submit = function (array $body, int $offset, int $bytes) use (
            $target, $index, $options, $includeEffects, $maxBytes, $report,
        ): array {
            $aliases = $target?->verify();
            $response = WriteCacheInvalidator::submit(
                $this->client,
                $index,
                fn () => $this->client->bulk(['index' => $index, 'body' => $body] + $options),
                ...($aliases ?? []),
            );
            $effects = $includeEffects ? new WriteEffects() : null;
            $failures = [];
            $failed = $this->checkBatch(
                $index, $body, $response, $aliases, $effects,
                $report ? static function (int $status, int $i) use (&$failures, $offset): void {
                    $failures[] = $offset + $i;
                } : null,
            );
            return self::summary($response['items'], $response['took'], $failed, $effects, $maxBytes === null ? null : $bytes, $failures)
                + ($report ? ['input_offset' => $offset] : []);
        };

        $body = [];
        $start = $count = $bytes = 0;

        foreach ($operations as $operation) {
            try {
                if ($action !== null) {
                    $operation = self::withAction($action, $operation);
                }
                if ($maxBytes === null) {
                    $this->append($body, $operation, snapshot: true);
                } else {
                    $lines = [];
                    $this->append($lines, $operation, snapshot: false);
                    [$lines, $size] = BulkNdjson::prepare($lines);
                    if ($size > $maxBytes) {
                        throw new InvalidArgumentException("Encoded operation requires {$size} bytes, max_bytes is {$maxBytes}.");
                    }
                }
            } catch (InvalidArgumentException $e) {
                $offset = $start + $count;
                throw new InvalidArgumentException(
                    "Invalid bulk input at offset {$offset} (first unsubmitted offset {$start}). " . $e->getMessage(), 0, $e
                );
            }
            if ($maxBytes !== null) {
                // 以完整操作为边界，超限时只提交前一批，暂停期间不写预读项。
                if ($bytes + $size > $maxBytes) {
                    yield $submit($body, $start, $bytes);
                    $start += $count;
                    $body = [];
                    $count = $bytes = 0;
                }
                array_push($body, ...$lines);
                $bytes += $size;
            }
            if (++$count === $chunkSize || $bytes === $maxBytes) {
                yield $submit($body, $start, $bytes);
                $start += $count;
                $body = [];
                $count = $bytes = 0;
            }
        }
        if ($count > 0) {
            yield $submit($body, $start, $bytes);
        }
    }

    private static function summary(
        array $items,
        int $took,
        int $failed,
        ?WriteEffects $effects,
        ?int $bytes,
        array $failures,
    ): array {
        $summary = [
            'errors' => $failed > 0,
            'items' => $items,
            'took' => $took,
            'succeeded' => count($items) - $failed,
            'failed' => $failed,
        ];
        if ($effects !== null) {
            $summary['write_effects'] = $effects->summary();
        }
        if ($bytes !== null) {
            $summary['ndjson_bytes'] = $bytes;
        }
        if ($effects !== null || $bytes !== null) {
            $summary['failed_offsets'] = $failures;
        }
        return $summary;
    }

    /** @param iterable<array{id?:int|string,document:array,routing?:string|int}> $documents */
    public function indexMany(string $index, iterable $documents, array $options = [], int $chunkSize = 500): array
    {
        return $this->collect($index, $documents, $options, $chunkSize, 'index');
    }

    /** @param iterable<array{id:int|string,document:array,routing?:string|int}> $documents */
    public function createMany(string $index, iterable $documents, array $options = [], int $chunkSize = 500): array
    {
        return $this->collect($index, $documents, $options, $chunkSize, 'create');
    }

    /** @param iterable<array{id:int|string,document:array,routing?:string|int}> $documents */
    public function updateMany(string $index, iterable $documents, array $options = [], int $chunkSize = 500): array
    {
        return $this->collect($index, $documents, $options, $chunkSize, 'update');
    }

    /** @param iterable<array{id:int|string,document:array,routing?:string|int}> $documents */
    public function upsertMany(string $index, iterable $documents, array $options = [], int $chunkSize = 500): array
    {
        return $this->collect($index, $documents, $options, $chunkSize, 'upsert');
    }

    /** @param iterable<int|string> $ids */
    public function deleteMany(string $index, iterable $ids, array $options = [], int $chunkSize = 500): array
    {
        return $this->collect($index, $ids, $options, $chunkSize, 'delete');
    }

    private static function withAction(string $action, mixed $row): array
    {
        if ($action === 'delete') {
            return ['action' => $action, 'id' => $row];
        }
        if (!is_array($row) || array_key_exists('action', $row)) {
            throw new InvalidArgumentException('A bulk document must be an array without an action key.');
        }
        return ['action' => $action] + $row;
    }

    private function append(array &$body, mixed $operation, bool $snapshot): void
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
            return;
        }

        $document = $operation['document'] ?? null;
        if (!is_array($document)) {
            throw new InvalidArgumentException('A bulk document must be an array.');
        }
        WriteGuard::document($document);
        $verb = $action === 'upsert' ? 'update' : $action;
        // 索引名只在请求路径中指定。自动生成 ID 时元数据需编码为 {}。
        $body[] = [$verb => $metadata ?: new \stdClass()];
        $source = match ($action) {
            'update' => ['doc' => $document],
            'upsert' => ['doc' => $document, 'doc_as_upsert' => true],
            default => $document,
        };
        // 开启字节限制时，调用方紧接着编码整行，已固定本项内容。
        $body[] = $snapshot ? BulkNdjson::snapshot($source) : $source;
    }

    /**
     * 每批立即失效缓存，即使后续批次中断也不会遗漏已写入的数据。
     * @param list<string>|null $aliases 已核验物理索引的别名。null 表示允许通过别名写入。
     */
    private function checkBatch(
        string $index,
        array $body,
        array $response,
        ?array $aliases,
        ?WriteEffects $effects,
        ?\Closure $onFailure,
    ): int {
        $written = [];
        $resolve = [];
        $missingTarget = false;
        try {
            $failed = BulkItem::inspect(
                $response,
                $body,
                onSuccess: static function (string $target) use (&$written): void {
                    $written[$target] = $target;
                },
                onFailure: $onFailure,
                // 严格物理模式已在本批写入前核验索引身份和别名。
                onCreation: $aliases !== null ? null : static function (?string $target) use (&$resolve, $index): void {
                    $target ??= $index;
                    $resolve[$target] = $target;
                },
                effects: $effects,
                // 超时或 5xx 可能发生在已提交之后。删除和严格物理写入也需要重新核对绑定。
                onUnknown: static function (?string $target) use (&$resolve, &$missingTarget, $index): void {
                    if ($target === null) {
                        $missingTarget = true;
                        $target = $index;
                    }
                    $resolve[$target] = $target;
                },
            );
            // 自定义客户端可能在逐项结果之外报告整批超时，不能把该批汇总为成功。
            if (!empty($response['timed_out']) || isset($response['error'])) {
                throw new UnexpectedValueException('Unconfirmed Elasticsearch bulk response. Check the results before retrying.');
            }
            // 处理完整批次后再报错，保证所有成功项实际写入的索引都能失效。
            if ($aliases !== null && array_diff($written, [$index])) {
                throw new UnexpectedValueException('Bulk wrote to a different physical index. Check the results before retrying.');
            }
        } catch (UnexpectedValueException $e) {
            // 不完整的响应可能缺少已写入的物理索引，尽量通过别名补全。
            WriteCacheInvalidator::invalidateResolved($this->client, $index, ...array_values($written + $resolve), ...($aliases ?? []));
            throw $e;
        }
        $targets = [$index, ...array_values($written), ...($aliases ?? [])];
        if ($resolve !== []) {
            WriteCacheInvalidator::createdTargets(
                $this->client,
                $targets,
                array_values($resolve),
                confirmed: !$missingTarget,
            );
        } elseif ($written !== []) {
            WriteCacheInvalidator::invalidateFor($this->client, ...$targets);
        }
        return $failed;
    }
}
