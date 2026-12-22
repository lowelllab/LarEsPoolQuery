<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Advanced;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Contracts\CapabilitiesInterface;
use Lowell\EsQueryBuilder\Contracts\EsClientInterface;
use Lowell\EsQueryBuilder\Query\QueryValidator;
use Lowell\EsQueryBuilder\Support\WriteGuard;
use UnexpectedValueException;

/**
 * 返回原始搜索响应，保留每条命中的 _score。filter 接受单个查询子句或按 AND 合并的子句列表。
 */
final class VectorSearch
{
    private const FLOAT32_MAX = 3.4028234663852886e38;

    public function __construct(
        private readonly EsClientInterface $client,
        private readonly CapabilitiesInterface $capabilities,
    ) {
    }

    /** 顶层 knn 在选取候选文档时就应用过滤条件。 */
    public function knn(
        string $index,
        string $field,
        array $vector,
        int $k = 10,
        int $numCandidates = 100,
        array $filter = [],
    ): array {
        self::assertVector($vector);
        if ($numCandidates < $k || $numCandidates > 10000) {
            throw new InvalidArgumentException('numCandidates must be at least k and at most 10000.');
        }
        $knn = ['field' => $field, 'query_vector' => $vector, 'k' => $k, 'num_candidates' => $numCandidates];
        if ($filter !== []) {
            $knn['filter'] = self::filters($filter);
        }
        return $this->search(EsFeature::KNN_SEARCH, $index, $field, $k, ['knn' => $knn]);
    }

    /** 精确扫描过滤后的向量，返回 cosineSimilarity + 1.0。 */
    public function exact(
        string $index,
        string $field,
        array $vector,
        int $k = 10,
        array $filter = [],
    ): array {
        self::assertVector($vector, cosine: true);
        $filters = self::filters($filter);
        $filters[] = ['exists' => ['field' => $field]];
        $query = ['script_score' => [
            'query' => ['bool' => ['filter' => $filters]],
            'script' => [
                'lang' => 'painless',
                'source' => 'cosineSimilarity(params.query_vector, params.field) + 1.0',
                'params' => ['query_vector' => $vector, 'field' => $field],
            ],
        ]];
        return $this->search(EsFeature::VECTOR_SCRIPT_SCORE, $index, $field, $k, ['query' => $query]);
    }

    /** 使用 semantic_text 字段配置的推理端点。 */
    public function semantic(
        string $index,
        string $field,
        string $query,
        int $size = 10,
        array $filter = [],
    ): array {
        if (preg_match('/\S/u', $query) !== 1) {
            throw new InvalidArgumentException('Semantic search requires non-empty query text.');
        }
        $clause = ['semantic' => ['field' => $field, 'query' => $query]];
        if ($filter !== []) {
            $clause = ['bool' => ['must' => [$clause], 'filter' => self::filters($filter)]];
        }
        return $this->search(EsFeature::SEMANTIC_SEARCH, $index, $field, $size, ['query' => $clause]);
    }

    private function search(EsFeature $feature, string $index, string $field, int $size, array $body): array
    {
        WriteGuard::target($index);
        if (preg_match('/^[\pL\pM\pN_@-]+(?:\.[\pL\pM\pN_@-]+)*$/uD', $field) !== 1) {
            throw new InvalidArgumentException('Expected one explicit field path for vector search.');
        }
        if ($size < 1) {
            throw new InvalidArgumentException('Vector search requires a positive k or size.');
        }

        $this->capabilities->assertSupports($feature);
        $response = $this->client->search([
            'index' => $index,
            'allow_partial_search_results' => false,
            'body' => ['size' => $size] + $body,
        ]);
        ResponseGuard::assertComplete($response);
        $hits = $response['hits']['hits'] ?? null;
        if (!is_array($hits) || !array_is_list($hits) || count($hits) > $size) {
            throw new UnexpectedValueException('Expected a list of Elasticsearch vector search hits.');
        }
        foreach ($hits as $hit) {
            $score = $hit['_score'] ?? null;
            if ((!is_int($score) && !is_float($score)) || !is_finite($score) || $score < 0) {
                throw new UnexpectedValueException('Expected a finite, non-negative vector search score.');
            }
        }
        return $response;
    }

    private static function assertVector(array $vector, bool $cosine = false): void
    {
        // 具体维度和相似度由索引映射决定。这里只检查公共边界，不额外请求 mapping。
        if (!$vector || !array_is_list($vector) || count($vector) > 4096) {
            throw new InvalidArgumentException('Expected a vector with 1 to 4096 dimensions.');
        }
        $nonzero = false;
        foreach ($vector as $value) {
            if ((!is_int($value) && !is_float($value)) || !is_finite($value) || abs($value) > self::FLOAT32_MAX) {
                throw new InvalidArgumentException('Vector elements must be finite float32 values.');
            }
            $nonzero = $nonzero || $value != 0;
        }
        if ($cosine && !$nonzero) {
            throw new InvalidArgumentException('Cosine similarity requires a non-zero query vector.');
        }
    }

    /** @return list<array> 统一为 filter 数组，保持每个子查询的布尔边界。 */
    private static function filters(array $filter): array
    {
        // 仅在入口做一次递归语义检查，包括 constant_score、function_score 等包装查询。
        QueryValidator::assertQueryBooleans($filter, 'vector filter');
        self::assertFilterStructure($filter);
        return array_is_list($filter) ? $filter : [$filter];
    }

    private static function assertFilterStructure(array $filter): void
    {
        $clauses = array_is_list($filter) ? $filter : [$filter];
        foreach ($clauses as $clause) {
            if (!is_array($clause) || count($clause) !== 1) {
                throw new InvalidArgumentException('Each vector filter must contain exactly one query clause.');
            }
            $type = array_key_first($clause);
            $body = $clause[$type];
            if (!is_string($type) || trim($type) === '' || !is_array($body) || array_is_list($body)
                || in_array($type, ['query', 'filter', 'must', 'must_not', 'should'], true)) {
                throw new InvalidArgumentException('Expected a named query with a non-empty object in vector filter.');
            }
            if ($type === 'bool') {
                $conditions = array_diff_key($body, array_flip(['minimum_should_match', 'boost', 'adjust_pure_negative', '_name']));
                if (!$conditions) {
                    throw new InvalidArgumentException('A vector bool filter requires at least one condition.');
                }
                foreach ($conditions as $key => $condition) {
                    QueryValidator::assertBooleanClause((string) $key);
                    if (!is_array($condition) || !$condition) {
                        throw new InvalidArgumentException('Expected non-empty vector bool filter clauses.');
                    }
                    self::assertFilterStructure($condition);
                }
            } elseif ($type === 'nested') {
                if (!is_string($body['path'] ?? null) || trim($body['path']) === ''
                    || !is_array($body['query'] ?? null) || array_is_list($body['query'])) {
                    throw new InvalidArgumentException('A nested vector filter requires a path and a query object.');
                }
                self::assertFilterStructure($body['query']);
            }
        }
    }
}
