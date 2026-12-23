<?php

namespace Lowell\EsQueryBuilder\Query;

use InvalidArgumentException;
use Lowell\EsQueryBuilder\Util\EsQueryString;

/** @internal 组装布尔条件，闭包始终使用继承了 mapping 的独立子查询。 */
trait BuildsConditions
{
    /**
     * 模拟 Laravel where：支持等值、范围、模糊查询等，新增闭包支持（嵌套子查询）
     * @param string|\Closure $field 字段名或闭包（子查询）
     * @param mixed $operator 操作符（当$field为字符串时有效）
     * @param mixed $value 值（当$field为字符串时有效）
     * @param string $boolean 逻辑类型（must/should/must_not/filter）
     * @return $this
     */
    public function where($field, $operator = null, $value = null, $boolean = 'must')
    {
        $this->assertBooleanClause($boolean);

        if ($field instanceof \Closure) {
            return $this->addConditionGroup($field, $boolean, 'where');
        }

        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        // dis_max 没有目标字段，不能走字段前缀和 mapping 解析。
        if ($operator === 'dis_max') {
            QueryValidator::assertDisMax($field, $value);
            $this->dsl['query']['bool'][$boolean][] = ['dis_max' => $value];
            return $this;
        }

        if (!self::nonBlankString($field) || !self::nonBlankString($operator)) {
            throw new InvalidArgumentException('where requires a non-empty field name and operator.');
        }
        if ($value === null) {
            throw new InvalidArgumentException('Use whereNull() or whereNotNull() to query missing fields.');
        }
        $condition = $this->buildWhereCondition($field, $operator, $value);

        if ($condition) {
            $this->dsl['query']['bool'][$boolean][] = $condition;
        } else {
            $this->queryLog('warning', 'Invalid where condition');
        }

        return $this;
    }

    public function orWhere($field, $operator = null, $value = null)
    {
        if ($field instanceof \Closure) {
            return $this->addConditionGroup($field, 'should', 'orWhere');
        }

        // 两参数形式：orWhere('status', 'active') => operator '='
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        // 非闭包：走普通字段逻辑，但强制 should
        return $this->where($field, $operator, $value, 'should');
    }

    public function whereNested($path, \Closure $callback, $boolean = 'must')
    {
        $this->assertBooleanClause($boolean);
        if (!self::nonBlankString($path)) {
            throw new InvalidArgumentException('whereNested requires a non-empty path.');
        }
        return $this->addConditionGroup($callback, $boolean, 'whereNested', $this->qualifyField($path));
    }

    /**
     * 在同一子对象内精确匹配所有固定条件，并用一个 terms 匹配任一候选值。
     * @param array<string, scalar|\BackedEnum> $conditions 传 [] 时只限制候选字段
     * @param non-empty-array<array-key, scalar|\BackedEnum> $values
     */
    public function whereNestedIn(
        string $path,
        array $conditions,
        string $field,
        array $values,
        string $boolean = 'filter'
    ): static {
        $unique = self::nestedValues($field, $values);

        return $this->whereNested($path, static function (self $child) use ($conditions, $field, $unique) {
            foreach ($conditions as $key => $value) {
                if (!self::nonBlankString($key)) {
                    throw new InvalidArgumentException('whereNestedIn expects named fields for fixed conditions.');
                }
                $value = QueryValidator::enumValue($value);
                self::assertNestedValue($value);
                $child->where($key, 'term', $value, 'filter');
            }
            $child->whereIn($field, $unique, 'filter');
        }, $boolean);
    }

    /**
     * 同一属性多选，不同属性分别在独立的 nested 子对象上过滤。
     * @param non-empty-array<string, non-empty-array<array-key, scalar|\BackedEnum>> $attributes
     */
    public function whereAttributes(
        array $attributes,
        string $path = 'product_param',
        string $nameField = 'name_cn.keyword',
        string $valueField = 'value_cn.keyword'
    ): static {
        // 整批成功后才追加条件，避免后续属性无效时留下部分过滤。
        $query = clone $this;
        $query->appendAttributes($attributes, $path, $nameField, $valueField);
        $this->dsl = $query->dsl;
        return $this;
    }

    private function appendAttributes(array $attributes, string $path, string $nameField, string $valueField): void
    {
        if ($attributes === []) {
            throw new InvalidArgumentException('whereAttributes requires at least one attribute.');
        }
        foreach ($attributes as $name => $values) {
            if (!is_string($name) || !is_array($values)) {
                throw new InvalidArgumentException('whereAttributes expects attribute names mapped to value arrays.');
            }
            $this->whereNestedIn($path, [$nameField => $name], $valueField, $values);
        }
    }

    private static function nonBlankString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    /** @return non-empty-list<scalar> */
    private static function nestedValues(string $field, array $values): array
    {
        if (trim($field) === '' || $values === []) {
            throw new InvalidArgumentException('whereNestedIn requires a field and at least one value.');
        }
        $unique = [];
        foreach ($values as $value) {
            $value = QueryValidator::enumValue($value);
            self::assertNestedValue($value);
            // array_unique 会将不同类型的 0、"0" 等候选值合并。
            $unique[serialize($value)] = $value;
        }
        return array_values($unique);
    }

    private static function assertNestedValue(mixed $value): void
    {
        if (!is_scalar($value) || (is_string($value) && trim($value) === '')
            || (is_float($value) && !is_finite($value))) {
            throw new InvalidArgumentException('Nested filters require non-empty strings, finite numbers or booleans.');
        }
    }

    /** @return $this */
    private function addConditionGroup(\Closure $callback, string $boolean, string $method, ?string $path = null): self
    {
        $sub = $this->newSubBuilder();
        if ($path !== null) {
            $sub->useFieldPrefix($path);
        }
        $callback($sub);

        $bool = $sub->dsl['query']['bool'] ?? [];
        if (!array_filter($bool)) {
            $this->queryLog('warning', 'Query closure contains no valid conditions');
            return $this;
        }
        $context = $path === null ? "{$method}() closure" : sprintf('whereNested("%s") closure', $path);
        $this->assertShouldSemanticsAreExplicit($bool, $context);

        $this->acceptConditionMapping($sub);
        $query = ['bool' => $bool];
        $this->dsl['query']['bool'][$boolean][] = $path === null
            ? $query
            : ['nested' => ['path' => $path, 'query' => $query]];
        return $this;
    }

    protected function assertShouldSemanticsAreExplicit(array $bool, string $context): void
    {
        QueryValidator::assertShouldSemanticsAreExplicit($bool, $context);
    }

    protected function assertBooleanClause(string $boolean): void
    {
        QueryValidator::assertBooleanClause($boolean);
    }

    protected function guardListValue(string $field, string $operator, $value, array $queryRule): void
    {
        QueryValidator::guardListValue($field, $operator, $value, $queryRule);
    }

    protected function buildWhereCondition($field, $operator, $value)
    {
        $operator = strtolower((string) $operator);
        // 多字段选项自带目标字段，避免查询 multi_match / query_string 伪字段的 mapping。
        if (is_array($value) && in_array($operator, ['multi_match', 'query_string'], true)) {
            $this->guardListValue($field, $operator, $value, []);
            if (array_key_exists('fields', $value)) {
                $value['fields'] = $this->qualifySearchFields($value['fields']);
            }
            return QueryCompiler::condition($field, $operator, $value, []);
        }

        $field = $this->qualifyField($field);
        // 显式 term、范围等不依赖字段推断。直接校验并编译，避免映射重试掩盖参数错误。
        if (!in_array($operator, ['=', '!=', '<>', 'match_phrase', 'like', 'not like'], true)) {
            $this->guardListValue($field, $operator, $value, []);
            return QueryCompiler::condition($field, $operator, $value, []);
        }
        $dynamicChecked = $this->assertCompatibleMapping($field, $operator);
        $rule = $this->getQueryRuleByFieldType($field);
        $this->guardListValue($field, $operator, $value, $rule);

        if ($operator === 'like' || $operator === 'not like') {
            $field = $this->wildcardTargetField($field, $rule);
        }
        $condition = QueryCompiler::condition($field, $operator, $value, $rule, $this->config['like_preserve_whitespace']);
        // 校验或编译失败没有留下条件，下一次推断仍要检查共享映射版本。
        $this->mappingCheckedForConditions = true;
        $this->dynamicMappingChecked = $dynamicChecked;
        return $condition;
    }

    /**
     * whereIn 条件查询
     */
    public function whereIn(string $field, array $values, $boolean = 'must')
    {
        return $this->where($field, 'in', $values, $boolean);
    }

    /**
     * whereNotIn 条件查询
     */
    public function whereNotIn(string $field, array $values, $boolean = 'must')
    {
        return $this->where($field, 'not in', $values, $boolean);
    }

    /**
     * whereNull 条件查询（字段不存在）
     * 默认写入 must 子句中的「must_not exists」结构；也可挂到 should/filter/must_not。
     */
    public function whereNull(string $field, string $boolean = 'must')
    {
        $this->assertBooleanClause($boolean);
        $field = $this->qualifyField($field);
        $clause = ['bool' => ['must_not' => [['exists' => ['field' => $field]]]]];
        if ($boolean === 'must_not') {
            // 否定「不存在」≈ 必须存在
            $this->dsl['query']['bool']['must'][] = ['exists' => ['field' => $field]];
            return $this;
        }
        $this->dsl['query']['bool'][$boolean][] = $clause;
        return $this;
    }

    /**
     * orWhereNull — should 语义下的空值条件
     */
    public function orWhereNull(string $field)
    {
        return $this->whereNull($field, 'should');
    }

    /**
     * whereNotNull 条件查询
     */
    public function whereNotNull(string $field, string $boolean = 'must')
    {
        $this->assertBooleanClause($boolean);
        $this->dsl['query']['bool'][$boolean][] = ['exists' => ['field' => $this->qualifyField($field)]];
        return $this;
    }

    /**
     * whereBetween 条件查询
     */
    public function whereBetween(string $field, array $values)
    {
        return $this->where($field, 'between', $values);
    }

    /**
     * whereNotBetween 条件查询
     */
    public function whereNotBetween(string $field, array $values)
    {
        return $this->where($field, 'not between', $values);
    }

    public function minimumShouldMatch($value)
    {
        QueryValidator::assertMinimumShouldMatch($value, 'query');
        if (!isset($this->dsl['query']['bool'])) {
            $this->dsl['query']['bool'] = [];
        }
        $this->dsl['query']['bool']['minimum_should_match'] = $value;
        return $this;
    }

    /**
     * 带操作符的 match 查询
     */
    public function whereMatch($field, $value, $operator = 'or', $boolean = 'must')
    {
        return $this->where($field, 'match', [
            'query' => $value,
            'operator' => $operator
        ], $boolean);
    }

    /**
     * 带 minimum_should_match 的 match 查询
     */
    public function whereMatchWithMinimumShouldMatch($field, $value, $minimumShouldMatch, $boolean = 'must')
    {
        return $this->where($field, 'match', [
            'query' => $value,
            'minimum_should_match' => $minimumShouldMatch
        ], $boolean);
    }

    /**
     * 带 slop 的 match_phrase 查询
     */
    public function whereMatchPhraseWithSlop($field, $value, $exa = [], $boolean = 'must')
    {
        return $this->where($field, 'match_phrase', array_merge([
            'query' => $value,
        ], $exa), $boolean);
    }

    /**
     * dis_max 查询
     */
    public function whereDisMax($queries, $tieBreaker = null, $boost = null, $boolean = 'must')
    {
        $disMaxParams = [
            'queries' => $queries
        ];

        if ($tieBreaker !== null) {
            $disMaxParams['tie_breaker'] = $tieBreaker;
        }

        if ($boost !== null) {
            $disMaxParams['boost'] = $boost;
        }

        return $this->where('dis_max', 'dis_max', $disMaxParams, $boolean);
    }

    /**
     * query_string 查询
     */
    public function whereQueryString($query, $fields = null, $boolean = 'must', bool $escape = true)
    {
        $query = QueryValidator::enumValue($query);
        if ($escape && is_string($query)) {
            $query = EsQueryString::escapeQueryString($query);
        }
        $queryStringParams = [
            'query' => $query
        ];

        if ($fields !== null) {
            $queryStringParams['fields'] = $fields;
        }

        return $this->where('query_string', 'query_string', $queryStringParams, $boolean);
    }

    /**
     * multi_match 查询
     */
    public function whereMultiMatch($query, $fields, $boolean = 'must')
    {
        $multiMatchParams = [
            'query' => $query,
            'fields' => $fields
        ];

        return $this->where('multi_match', 'multi_match', $multiMatchParams, $boolean);
    }

    /**
     * 通过数组批量构建查询条件，默认添加到should子句
     *
     * @param array $conditions 支持字段键值对及 [field, operator, value] 三元组。
     *     列表操作符下，字段键的列表始终是值；需要单独指定操作符时请使用数字键三元组。
     * @param string $boolean 条件类型(must/should/filter/must_not)
     * @param string $defaultOperator 查询操作符(默认match)
     * @throws InvalidArgumentException
     * @return $this
     * @example
     * $builder->whereArray(["id" => "84638","isPi" => "1","tabIndex" => 0]);
     * $builder->whereArray($conditions, 'must', 'term'); // 使用must子句和term查询
     */
    public function whereArray(array $conditions, string $boolean = 'should', string $defaultOperator = 'match')
    {
        $this->assertBooleanClause($boolean);
        $listOperator = in_array(strtolower($defaultOperator), ['in', 'not in', 'between', 'not between'], true);

        // 整批校验通过后才写回，避免后续非法列表在原查询上留下部分条件。
        $query = clone $this;
        foreach ($conditions as $key => $value) {
            $triple = is_array($value) && array_is_list($value) && count($value) === 3;
            if (is_int($key) && !$triple) {
                throw new InvalidArgumentException('whereArray expects [field, operator, value] at numeric keys.');
            }
            // 保留 ['c1' => ['status', '>', 5]]，但不能把 in 的三个候选值当作查询指令。
            if ($triple && (is_int($key) || !$listOperator)) {
                [$field, $operator, $value] = $value;
            } else {
                $field = $key;
                $operator = $defaultOperator;
            }

            if (!self::nonBlankString($field) || !self::nonBlankString($operator) || $value === null) {
                throw new InvalidArgumentException('whereArray requires a field, an operator and a non-null value.');
            }
            $query->where($field, $operator, $value, $boolean);
        }
        $this->acceptConditionMapping($query);
        $this->dsl = $query->dsl;
        return $this;
    }
}
