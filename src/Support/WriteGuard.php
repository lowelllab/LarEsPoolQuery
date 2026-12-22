<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Support;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Query\QueryValidator;

/** @internal 写操作只允许一个明确的目标，调用端不能通过选项替换路径或请求体。 */
final class WriteGuard
{
    public static function target(string $name): void
    {
        if ($name === '' || strlen($name) > 255 || $name === '.' || $name === '..'
            || str_contains('_+-', $name[0])
            || preg_match('~[\s\x00-\x1f\x7f\\\\/*?"<>|,#:%]~u', $name) !== 0) {
            throw new InvalidArgumentException('Expected a single explicit Elasticsearch index or alias name.');
        }
    }

    public static function id(string|int $id): string
    {
        $id = (string) $id;
        if (trim($id) === '' || $id === '.' || $id === '..' || strlen($id) > 512) {
            throw new InvalidArgumentException('Expected a non-empty document ID of at most 512 bytes.');
        }
        return $id;
    }

    public static function document(array $document): void
    {
        if (array_is_list($document)) {
            throw new InvalidArgumentException('Expected a non-empty document with named fields.');
        }
    }

    /** 管理器专用选项，不进入官方 SDK 的请求参数。 */
    public static function includeWriteEffects(array $options): bool
    {
        if (!array_key_exists('include_write_effects', $options)) {
            return false;
        }
        $value = $options['include_write_effects'];
        if (!in_array($value, [true, false, 'true', 'false'], true)) {
            throw new InvalidArgumentException('include_write_effects must be a boolean.');
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** 只接收明确的查询子句。空 bool、纯排除条件和 match_all 可能意外改写整个索引。 */
    public static function query(array $query): void
    {
        $type = array_key_first($query);
        $body = $query[$type] ?? null;
        if (count($query) !== 1 || !is_array($body) || array_is_list($body)) {
            throw new InvalidArgumentException('Expected one non-empty query clause.');
        }
        if (in_array($type, ['ids', 'term', 'terms', 'exists'], true)) {
            return;
        }
        if (in_array($type, ['range', 'match', 'match_phrase', 'prefix'], true)) {
            $value = reset($body);
            if (count($body) !== 1) {
                throw new InvalidArgumentException("Expected one field for {$type}.");
            }
            if ($type === 'range') {
                $bounds = is_array($value) ? array_intersect_key($value, array_flip(['gt', 'gte', 'lt', 'lte'])) : [];
                if (!$bounds || in_array(null, $bounds, true) || in_array('', $bounds, true)) {
                    throw new InvalidArgumentException('A write range requires a non-empty bound.');
                }
                return;
            }
            if (is_array($value)) {
                if (($value['zero_terms_query'] ?? 'none') !== 'none') {
                    throw new InvalidArgumentException('A write query cannot match all documents on zero terms.');
                }
                if ($type === 'match' && array_key_exists('minimum_should_match', $value)) {
                    QueryValidator::assertMinimumShouldMatch($value['minimum_should_match'], 'by-query match');
                }
                $value = $value[$type === 'prefix' ? 'value' : 'query'] ?? null;
            }
            if (!is_scalar($value) || (is_string($value) && trim($value) === '')) {
                throw new InvalidArgumentException("Expected a non-empty value for {$type}.");
            }
            return;
        }
        if ($type === 'nested' && is_array($body['query'] ?? null)) {
            self::query($body['query']);
            return;
        }
        if ($type === 'bool') {
            QueryValidator::assertShouldSemanticsAreExplicit($body, 'by-query write');
            $hasCondition = false;
            foreach (['must', 'filter', 'should', 'must_not'] as $key) {
                $clauses = $body[$key] ?? [];
                if (!is_array($clauses)) {
                    throw new InvalidArgumentException("Invalid bool.{$key} in write query.");
                }
                foreach (array_is_list($clauses) ? $clauses : [$clauses] as $clause) {
                    self::query(is_array($clause) ? $clause : []);
                    $hasCondition = $hasCondition || $key !== 'must_not';
                }
            }
            if ($hasCondition) {
                return;
            }
        }
        throw new InvalidArgumentException('By-query writes require an explicit supported positive condition.');
    }

    /** @param list<string> $allowed */
    public static function options(array $options, array $allowed, bool|string|null $defaultRefresh = null): array
    {
        // 未配置时不改变请求。单次调用可显式传 false，传 null 仍按非法选项处理。
        if ($defaultRefresh !== null) {
            $options += ['refresh' => $defaultRefresh];
        }
        foreach ($options as $key => $value) {
            if (!in_array($key, $allowed, true) || $value === null) {
                throw new InvalidArgumentException("Unknown or null Elasticsearch option: {$key}.");
            }
            if ($key === 'refresh' && $value !== 'wait_for') {
                if (!in_array($value, [true, false, 'true', 'false'], true)) {
                    throw new InvalidArgumentException('refresh must be true, false or wait_for.');
                }
                $options[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
            if ($key === 'routing' && ((!is_int($value) && !is_string($value)) || trim((string) $value) === '')) {
                throw new InvalidArgumentException('routing must be a non-empty string or integer.');
            }
            if (in_array($key, ['require_alias', 'realtime'], true)
                && !in_array($value, [true, false, 'true', 'false'], true)) {
                throw new InvalidArgumentException("{$key} must be a boolean.");
            }
            if (in_array($key, ['if_seq_no', 'if_primary_term', 'max_docs', 'retry_on_conflict'], true)) {
                $min = in_array($key, ['if_primary_term', 'max_docs'], true) ? 1 : 0;
                if (!is_int($value) || $value < $min) {
                    throw new InvalidArgumentException("{$key} must be an integer >= {$min}.");
                }
            }
        }
        if (isset($options['if_seq_no']) !== isset($options['if_primary_term'])) {
            throw new InvalidArgumentException('Supply if_seq_no and if_primary_term together.');
        }
        if (isset($options['if_seq_no']) && ($options['retry_on_conflict'] ?? 0) > 0) {
            throw new InvalidArgumentException(
                'A positive retry_on_conflict cannot be combined with if_seq_no and if_primary_term.'
            );
        }
        return $options;
    }
}
