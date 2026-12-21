<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use UnexpectedValueException;

/** 单文档操作使用明确的索引或别名。保留 ES 的 _id、_version、_seq_no 等元数据。 */
final class DocumentManager
{
    private const WRITE = ['routing', 'refresh', 'timeout', 'wait_for_active_shards'];
    private const CONCURRENCY = ['if_seq_no', 'if_primary_term'];
    private const READ = ['routing', 'preference', 'realtime'];

    public function __construct(
        private readonly DocumentClientInterface $client,
        private readonly bool|string|null $defaultRefresh = null,
        private readonly bool|string|null $defaultByQueryRefresh = null,
    ) {
    }

    public function exists(string $index, string|int $id, array $options = []): bool
    {
        return $this->client->exists($this->target($index, $id) + WriteGuard::options($options, self::READ));
    }

    public function get(string $index, string|int $id, array $options = []): array
    {
        $allowed = [...self::READ, '_source', '_source_includes', '_source_excludes'];
        return $this->client->get($this->target($index, $id) + WriteGuard::options($options, $allowed));
    }

    /** 只新增。同一 ID 已存在时由官方客户端抛出 409。 */
    public function create(string $index, string|int $id, array $document, array $options = []): array
    {
        WriteGuard::document($document);
        $params = $this->target($index, $id)
            + WriteGuard::options($options, [...self::WRITE, 'pipeline'], $this->defaultRefresh);
        $params['body'] = $document;
        return $this->write($index, fn () => $this->client->create($params));
    }

    /** 完整替换。显式传入 null 作为 ID 时由 Elasticsearch 生成 ID。 */
    public function index(string $index, string|int|null $id, array $document, array $options = []): array
    {
        WriteGuard::target($index);
        WriteGuard::document($document);
        $params = ['index' => $index, 'body' => $document];
        if ($id !== null) {
            $params['id'] = WriteGuard::id($id);
        }
        $allowed = [...self::WRITE, 'pipeline', 'require_alias'];
        if ($id !== null) {
            $allowed = [...$allowed, ...self::CONCURRENCY];
        }
        $params += WriteGuard::options($options, $allowed, $this->defaultRefresh);
        return $this->write($index, fn () => $this->client->index($params));
    }

    /** 仅合并给出的字段，缺失文档不会自动创建。 */
    public function update(string $index, string|int $id, array $changes, array $options = []): array
    {
        return $this->patch($index, $id, $changes, $options, false);
    }

    /** 缺失时使用给出的字段创建文档。 */
    public function upsert(string $index, string|int $id, array $document, array $options = []): array
    {
        return $this->patch($index, $id, $document, $options, true);
    }

    public function delete(string $index, string|int $id, array $options = []): array
    {
        $params = $this->target($index, $id)
            + WriteGuard::options($options, [...self::WRITE, ...self::CONCURRENCY], $this->defaultRefresh);
        return $this->write($index, fn () => $this->client->delete($params));
    }

    /** 对匹配文档替换指定的顶层字段。值使用参数传递，不拼入脚本。 */
    public function updateByQuery(string $index, array $query, array $changes, array $options = []): array
    {
        WriteGuard::document($changes);
        $params = $this->byQueryParams($index, $query, $options);
        $params['body']['script'] = [
            'lang' => 'painless',
            'source' => 'ctx._source.putAll(params.changes)',
            'params' => ['changes' => $changes],
        ];
        return $this->runByQuery($params, 'updated');
    }

    public function deleteByQuery(string $index, array $query, array $options = []): array
    {
        return $this->runByQuery($this->byQueryParams($index, $query, $options), 'deleted');
    }

    private function target(string $index, string|int $id): array
    {
        WriteGuard::target($index);
        return ['index' => $index, 'id' => WriteGuard::id($id)];
    }

    private function patch(string $index, string|int $id, array $changes, array $options, bool $upsert): array
    {
        WriteGuard::document($changes);
        $params = $this->target($index, $id);
        $allowed = [...self::WRITE, 'retry_on_conflict', 'require_alias'];
        if (!$upsert) {
            $allowed = [...$allowed, ...self::CONCURRENCY];
        }
        $params += WriteGuard::options($options, $allowed, $this->defaultRefresh);
        $params['body'] = ['doc' => $changes];
        if ($upsert) {
            $params['body']['doc_as_upsert'] = true;
        }
        return $this->write($index, fn () => $this->client->update($params));
    }

    private function write(string $index, callable $write): array
    {
        $response = WriteCacheInvalidator::submit($this->client, $index, $write);
        if (is_string($response['_index'] ?? null) && $response['_index'] !== '') {
            WriteCacheInvalidator::invalidateFor($this->client, $index, $response['_index']);
        } else {
            WriteCacheInvalidator::invalidateResolved($this->client, $index);
        }
        if (!in_array($response['result'] ?? null, ['created', 'updated', 'deleted', 'noop'], true)) {
            throw new UnexpectedValueException('Unconfirmed Elasticsearch document write. Check the document before retrying.');
        }
        return $response;
    }

    private function byQueryParams(string $index, array $query, array $options): array
    {
        WriteGuard::target($index);
        WriteGuard::query($query);
        // 按条件写入只支持布尔值，不能沿用普通写入的 wait_for。
        $options = WriteGuard::options(
            $options,
            [...self::WRITE, 'conflicts', 'max_docs', 'requests_per_second'],
            $this->defaultByQueryRefresh,
        );
        if (($options['refresh'] ?? null) === 'wait_for') {
            throw new InvalidArgumentException('By-query refresh only accepts true or false.');
        }
        if (!in_array($options['conflicts'] ?? 'abort', ['abort', 'proceed'], true)) {
            throw new InvalidArgumentException('conflicts must be abort or proceed.');
        }

        return ['index' => $index, 'body' => ['query' => $query]] + $options;
    }

    private function runByQuery(array $params, string $counter): array
    {
        try {
            $response = $counter === 'updated'
                ? $this->client->updateByQuery($params)
                : $this->client->deleteByQuery($params);
        } finally {
            // 多批操作即使超时或中止也可能已写入部分文档。
            WriteCacheInvalidator::invalidateResolved($this->client, $params['index']);
        }
        if (!is_int($response[$counter] ?? null) || ($response['timed_out'] ?? true)
            || ($response['failures'] ?? null) !== []) {
            throw new ByQueryException($response);
        }
        return $response;
    }
}
