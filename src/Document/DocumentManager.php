<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Document;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Cache\WriteCacheInvalidator;
use Lowell\EsQueryBuilder\Contracts\DocumentClientInterface;
use Lowell\EsQueryBuilder\Support\WriteEffects;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use Lowell\EsQueryBuilder\Support\WriteResponse;
use UnexpectedValueException;

/** 单文档操作使用明确的索引或别名。保留 ES 的 _id、_version、_seq_no 等元数据。 */
final class DocumentManager
{
    private const WRITE = ['routing', 'refresh', 'timeout', 'wait_for_active_shards'];
    private const SINGLE = [...self::WRITE, 'include_write_effects'];
    private const CONCURRENCY = ['if_seq_no', 'if_primary_term'];
    private const READ = ['routing', 'preference', 'realtime'];
    private readonly WriteVisibility $visibility;

    public function __construct(
        private readonly DocumentClientInterface $client,
        bool|string|null $defaultRefresh = null,
        bool|string|null $defaultByQueryRefresh = null,
        string $visibility = 'eventual',
    ) {
        $this->visibility = new WriteVisibility($visibility, $defaultRefresh, $defaultByQueryRefresh);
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
            + $this->visibility->options($options, [...self::SINGLE, 'pipeline']);
        $params['body'] = $document;
        return $this->write('create', $params);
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
        $allowed = [...self::SINGLE, 'pipeline', 'require_alias'];
        if ($id !== null) {
            $allowed = [...$allowed, ...self::CONCURRENCY];
        }
        $params += $this->visibility->options($options, $allowed);
        return $this->write('index', $params);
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
            + $this->visibility->options($options, [...self::SINGLE, ...self::CONCURRENCY]);
        return $this->write('delete', $params);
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
        $allowed = [...self::SINGLE, 'retry_on_conflict', 'require_alias'];
        if (!$upsert) {
            $allowed = [...$allowed, ...self::CONCURRENCY];
        }
        $params += $this->visibility->options($options, $allowed);
        $params['body'] = ['doc' => $changes];
        if ($upsert) {
            $params['body']['doc_as_upsert'] = true;
        }
        return $this->write('update', $params);
    }

    /** @param 'index'|'create'|'update'|'delete' $action */
    private function write(string $action, array $params): array
    {
        $index = $params['index'];
        $includeEffects = WriteGuard::includeWriteEffects($params);
        unset($params['include_write_effects']);
        $response = WriteCacheInvalidator::submit($this->client, $index, fn () => $this->client->$action($params));
        $actual = $response['_index'] ?? null;
        $confirmed = WriteResponse::document($action, $response);
        if (!is_string($actual) || $actual === '') {
            WriteCacheInvalidator::invalidateResolved($this->client, $index);
        } elseif (!$confirmed || $response['result'] === 'created') {
            WriteCacheInvalidator::createdTargets($this->client, [$index], [$actual], $confirmed);
        } else {
            WriteCacheInvalidator::invalidateFor($this->client, $index, $actual);
        }
        if (!$confirmed) {
            throw new UnexpectedValueException('Unconfirmed Elasticsearch document write. Check the document before retrying.');
        }
        if ($includeEffects) {
            $response['write_effects'] = WriteEffects::document($action, $response);
        }
        return $response;
    }

    private function byQueryParams(string $index, array $query, array $options): array
    {
        WriteGuard::target($index);
        WriteGuard::query($query);
        $options = $this->visibility->options(
            $options,
            [...self::WRITE, 'conflicts', 'max_docs', 'requests_per_second'],
            byQuery: true,
        );
        if (!in_array($options['conflicts'] ?? 'abort', ['abort', 'proceed'], true)) {
            throw new InvalidArgumentException('conflicts must be abort or proceed.');
        }

        return ['index' => $index, 'body' => ['query' => $query]] + $options;
    }

    private function runByQuery(array $params, string $counter): array
    {
        // 仅用快照标记待失效目标，写入仍走原别名以保留过滤与路由。
        $before = WriteCacheInvalidator::snapshot($this->client, $params['index']);
        try {
            $response = $counter === 'updated'
                ? $this->client->updateByQuery($params)
                : $this->client->deleteByQuery($params);
        } finally {
            // 别名可能在批次间切换，超时或中止也可能已经写入旧索引。
            WriteCacheInvalidator::invalidateSnapshot($this->client, $params['index'], $before);
        }
        if (!WriteResponse::byQuery($response, $counter)) {
            throw new ByQueryException($response);
        }
        return $response;
    }
}
