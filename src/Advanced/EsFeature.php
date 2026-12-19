<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Advanced;

/** 最低版本指本包使用的具体请求形式，同时适用于服务端与官方 PHP SDK。 */
enum EsFeature: string
{
    case POINT_IN_TIME = 'point_in_time';
    case ES_SQL = 'es_sql';
    case VECTOR_SCRIPT_SCORE = 'vector_script_score';
    case KNN_SEARCH = 'knn_search';
    case ESQL = 'esql';
    case SEMANTIC_SEARCH = 'semantic_search';
    case ESQL_FORK = 'esql_fork';

    public function minimumVersion(): string
    {
        return match ($this) {
            self::POINT_IN_TIME, self::ES_SQL, self::VECTOR_SCRIPT_SCORE => '7.17.0',
            self::KNN_SEARCH => '8.4.0',
            self::ESQL => '8.11.0',
            self::SEMANTIC_SEARCH => '8.15.0',
            self::ESQL_FORK => '9.1.0',
        };
    }
}
