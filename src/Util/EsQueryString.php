<?php

namespace Lowell\EsQueryBuilder\Util;

/**
 * Escape helpers for query_string and wildcard user input.
 */
class EsQueryString
{
    /**
     * Escape Lucene query_string reserved characters and neutralise bare boolean operators.
     *
     * 只转义保留字符是不够的：Lucene 的 AND / OR / NOT / TO 是裸关键字，不受反斜杠转义影响。
     * 用户在搜索框输入 "NOT 任意词" 就能让 query_string 命中全库。Lucene 仅识别大写形态，
     * 降为小写即退化为普通词项，既堵住逻辑注入又保留用户想搜的字面内容。
     */
    public static function escapeQueryString(string $value): string
    {
        $escaped = preg_replace('/([+\-=&|><!(){}\[\]^"~*?:\\\\\/])/', '\\\\$1', $value) ?? $value;

        return preg_replace_callback(
            '/\b(AND|OR|NOT|TO)\b/',
            static fn (array $matches): string => strtolower($matches[1]),
            $escaped
        ) ?? $escaped;
    }

    /**
     * Escape wildcard metacharacters, then convert SQL-like % / _ if requested.
     */
    public static function escapeWildcard(string $value, bool $convertSqlLike = true): string
    {
        $escaped = str_replace(['\\', '*', '?'], ['\\\\', '\\*', '\\?'], $value);
        if ($convertSqlLike) {
            $escaped = str_replace(['%', '_'], ['*', '?'], $escaped);
        }
        return $escaped;
    }
}
