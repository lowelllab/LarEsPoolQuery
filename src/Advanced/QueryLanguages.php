<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Advanced;

use Generator;
use InvalidArgumentException;
use LogicException;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Contracts\EsqlClientInterface;
use Lowell\EsQueryBuilder\Contracts\SqlClientInterface;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use Throwable;
use UnexpectedValueException;

/** 查询文本由应用提供，外部输入通过 params 传递。 */
final class QueryLanguages
{
    private const EMPTY_PAGE_LIMIT = 32;

    public function __construct(
        private readonly EsClientInterface $client,
        private readonly CapabilitiesInterface $capabilities,
    ) {
    }

    /** 返回原始第一页。若含 cursor，调用方负责后续使用或显式关闭。 */
    public function sql(string $query, array $params = [], int $fetchSize = 1000): array
    {
        $body = self::sqlBody($query, $params, $fetchSize);
        $client = $this->sqlClient();
        $cursor = null;
        try {
            return self::sqlPage($client, $body, $cursor);
        } catch (Throwable $e) {
            self::release($client, $cursor);
            throw $e;
        }
    }

    /**
     * 逐行返回原始值，跨页连续编号。提前退出且仍持有生成器变量时，unset 可立即触发清理。
     *
     * @return Generator<int, list<mixed>>
     */
    public function sqlRows(string $query, array $params = [], int $fetchSize = 1000): Generator
    {
        $body = self::sqlBody($query, $params, $fetchSize);
        $client = $this->sqlClient();
        $cursor = null;
        $emptyPages = 0;
        try {
            do {
                $page = self::sqlPage($client, $body, $cursor);
                // SQL 可复用游标，空页也可能暂时没有匹配行。按连续无数据的续页次数限制请求。
                $emptyPages = $page['rows'] === [] ? $emptyPages + 1 : 0;
                if ($cursor !== null && $emptyPages >= self::EMPTY_PAGE_LIMIT) {
                    throw new UnexpectedValueException('SQL cursor returned too many consecutive empty pages.');
                }
                foreach ($page['rows'] as $row) {
                    yield $row;
                }
                $body = ['cursor' => $cursor];
            } while ($cursor !== null);
        } finally {
            self::release($client, $cursor);
        }
    }

    public function closeSqlCursor(string $cursor): array
    {
        if (trim($cursor) === '') {
            throw new InvalidArgumentException('Expected a non-empty SQL cursor.');
        }
        $response = $this->sqlClient()->sqlClearCursor(['body' => ['cursor' => $cursor]]);
        if (($response['succeeded'] ?? null) !== true) {
            throw new UnexpectedValueException('Elasticsearch did not confirm SQL cursor cleanup.');
        }
        return $response;
    }

    public function esql(string $query, array $params = []): array
    {
        $body = self::queryBody($query, $params);
        $this->capabilities->assertSupports(EsFeature::ESQL);
        if (!$this->client instanceof EsqlClientInterface) {
            throw new LogicException('The configured client must implement EsqlClientInterface for ES|QL.');
        }
        // 旧版本不识别 allow_partial_results，统一在响应端检查完整性。
        $response = $this->client->esqlQuery(['format' => 'json', 'body' => $body]);
        self::checkRows($response, 'values');
        return $response;
    }

    /**
     * @param list<string> $branches 仅接受应用信任的 ES|QL 处理命令片段。
     */
    public function esqlFork(string $index, array $branches, array $params = []): array
    {
        WriteGuard::target($index);
        if (!array_is_list($branches) || count($branches) < 2 || count($branches) > 8) {
            throw new InvalidArgumentException('ES|QL FORK requires a list of 2 to 8 branches.');
        }
        $parts = [];
        foreach ($branches as $branch) {
            if (!is_string($branch) || trim($branch) === '') {
                throw new InvalidArgumentException('Expected a non-empty ES|QL FORK branch.');
            }
            $parts[] = '(' . trim($branch) . ')';
        }
        $this->capabilities->assertSupports(EsFeature::ESQL_FORK);
        // FROM 的索引名用双引号。WriteGuard 已拒绝双引号和反斜杠。
        return $this->esql('FROM "' . $index . '" | FORK ' . implode(' ', $parts), $params);
    }

    private function sqlClient(): SqlClientInterface
    {
        $this->capabilities->assertSupports(EsFeature::ES_SQL);
        if (!$this->client instanceof SqlClientInterface) {
            throw new LogicException('The configured client must implement SqlClientInterface for SQL.');
        }
        return $this->client;
    }

    private static function sqlBody(string $query, array $params, int $fetchSize): array
    {
        if ($fetchSize < 1) {
            throw new InvalidArgumentException('SQL fetchSize must be positive.');
        }
        return self::queryBody($query, $params) + ['fetch_size' => $fetchSize];
    }

    private static function queryBody(string $query, array $params): array
    {
        if (trim($query) === '' || !array_is_list($params)) {
            throw new InvalidArgumentException('Expected a non-empty query and a list of parameters.');
        }
        return $params === [] ? ['query' => $query] : ['query' => $query, 'params' => $params];
    }

    private static function sqlPage(SqlClientInterface $client, array $body, ?string &$cursor): array
    {
        $response = $client->sqlQuery(['format' => 'json', 'body' => $body]);
        // 先接管新游标，即使页面校验失败也能清理。成功收到无游标的末页后 ES 自动释放。
        if (array_key_exists('cursor', $response)) {
            if (!is_string($response['cursor']) || trim($response['cursor']) === '') {
                throw new UnexpectedValueException('Invalid SQL cursor in Elasticsearch response.');
            }
            $cursor = $response['cursor'];
        }
        self::checkRows($response, 'rows');
        $cursor = $response['cursor'] ?? null;
        return $response;
    }

    private static function release(SqlClientInterface $client, ?string $cursor): void
    {
        if ($cursor !== null) {
            try {
                $client->sqlClearCursor(['body' => ['cursor' => $cursor]]);
            } catch (Throwable) {
                // 生成器销毁或请求已经失败，清理异常不能掩盖原始错误。
            }
        }
    }

    private static function checkRows(array $response, string $field): void
    {
        ResponseGuard::assertComplete($response);
        if (!is_array($response[$field] ?? null) || !array_is_list($response[$field])) {
            throw new UnexpectedValueException("Expected a list of {$field} in the Elasticsearch response.");
        }
        foreach ($response[$field] as $row) {
            if (!is_array($row) || !array_is_list($row)) {
                throw new UnexpectedValueException('Expected an array of values for each query row.');
            }
        }
    }
}
