<?php

class SelectSQLRewriter extends AbstractSQLRewriter
{
    private const GROUP_BY_PREFIX = 'GROUP BY ';
    private const GROUP_BY = 'GROUP BY';
    private const ORDER_BY = 'ORDER BY';
    private const AGGREGATE_PATTERN = '/\b(COUNT|SUM|AVG|MIN|MAX)\s*\(/i';
    private const WHITESPACE = " \t\n\r";
    private const SPACE_PATTERN = '/\s+/';
    private const ALIAS_PATTERN = '/^(.*?)\s+AS\s+([\w`"]+)\s*$/is';
    private const ALIAS_STRIP_PATTERN = '/\s+AS\s+[\w`"]+\s*$/i';
    private const IMPLICIT_ALIAS_PATTERN = '/\s+[\w`"]+\s*$/';
    private const NUMBER_PATTERN = '/^\d+(?:\.\d+)?$/';

    public function rewrite(): string
    {
        $sql = $this->original();

        // WordPress Site Health reads the SQL server version with SELECT VERSION().
        if (preg_match('/^\s*SELECT\s+VERSION\s*\(\s*\)\s*;?\s*$/i', $sql)) {
            return "SELECT '8.4.0' AS version";
        }

        if (false !== stripos($sql, 'information_schema')) {
            return $this->rewriteInformationSchema($sql);
        }

        $sql = SQLRewriteUtils::quoteCoreTableIdColumns($sql);
        $sql = preg_replace('/\bAS\s+\'([^\']+)\'/i', 'AS "$1"', $sql);
        $sql = $this->stripCalcFoundRows($sql);

        if (false !== strpos($sql, 'FOUND_ROWS()')) {
            $sql = $this->rewriteFoundRows();
        }

        $sql = $this->rewriteMySQLFunctions($sql);
        $sql = $this->ensureOrderByInSelect($sql);
        $sql = $this->wrapNonAggregatedSelectColumns($sql);
        $sql = $this->stripAggregateOnlyOrderBy($sql);
        $sql = $this->normalizeHavingClause($sql);
        $sql = SQLRewriteUtils::rewriteIntegerBooleans($sql);

        return $this->rewriteRowExpressions($sql);
    }

    /**
     * MySQL accepts ORDER BY on a pure aggregate query such as
     * SELECT COUNT(*) FROM ... ORDER BY comment_date_gmt DESC and simply
     * ignores the ordering. PostgreSQL rejects it because the ordered column
     * is not in GROUP BY or an aggregate. Remove the top-level ORDER BY when
     * the query has no GROUP BY and the select list contains only aggregates.
     */
    private function stripAggregateOnlyOrderBy(string $sql): string
    {
        $selectStart = strpos(strtoupper($sql), 'SELECT');
        $selectEnd = $selectStart === false ? null : SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $selectStart + 6);
        if ($selectStart === false || $selectEnd === null) {
            return $sql;
        }
        $orderPos = null;
        if (SQLRewriteUtils::findTopLevelKeywordPosition($sql, self::GROUP_BY, $selectEnd) === null) {
            $selectList = substr($sql, $selectStart + 6, $selectEnd - $selectStart - 6);
            $expressions = SQLRewriteUtils::splitTopLevel($selectList, ',');
            $nonAggregate = array_filter($expressions, static function (string $expression): bool {
                return preg_match(self::AGGREGATE_PATTERN, $expression) !== 1;
            });
            if (!empty($expressions) && empty($nonAggregate)) {
                $orderPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, self::ORDER_BY, $selectEnd);
            }
        }
        if ($orderPos === null) {
            return $sql;
        }
        $endPos = strlen($sql);
        foreach (['LIMIT', 'PROCEDURE', 'INTO', 'FOR', 'LOCK'] as $keyword) {
            $pos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, $keyword, $orderPos + 8);
            if ($pos !== null && $pos < $endPos) {
                $endPos = $pos;
            }
        }
        return substr($sql, 0, $orderPos) . substr($sql, $endPos);
    }

    private function stripCalcFoundRows(string $sql): string
    {
        if (false === stripos($sql, 'SQL_CALC_FOUND_ROWS')) {
            return $sql;
        }

        $sql = preg_replace('/\bSQL_CALC_FOUND_ROWS\b/i', '', $sql);
        $GLOBALS['pg4wp_numrows_query'] = $sql;

        if (PG4WP_DEBUG) {
            error_log('[' . microtime(true) . "] Number of rows required for :\n$sql\n---------------------\n", 3, PG4WP_LOG . 'pg4wp_NUMROWS.log');
        }

        return $sql;
    }

    private function rewriteFoundRows(): string
    {
        $sql = trim($GLOBALS['pg4wp_numrows_query'] ?? '');
        if ($sql === '') {
            return 'SELECT 0';
        }
        $sql = rtrim($sql, "; \t\n\r");
        $queryStart = stripos($sql, 'SELECT');
        $fromPos = $queryStart === false ? null : SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $queryStart + 6);
        if ($fromPos === null) {
            return $sql;
        }
        foreach (['ORDER BY', 'LIMIT'] as $clause) {
            $pos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, $clause, $fromPos + 4);
            if ($pos !== null) {
                $sql = rtrim(substr($sql, 0, $pos));
            }
        }
        $fromPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $queryStart + 6);
        if ($fromPos === null) {
            return $sql;
        }
        return 'SELECT COUNT(*) FROM ' . ltrim(substr($sql, $fromPos + 4));
    }

    private function rewriteInformationSchema(string $sql): string
    {
        // WordPress Site Health database size query.
        if (false !== strpos($sql, "SELECT TABLE_NAME AS 'table', TABLE_ROWS AS 'rows', SUM(data_length + index_length)")) {
            $tables = null;
            if (preg_match('/TABLE_NAME\s+IN\s*\(([^)]*)\)/i', $sql, $inMatch)) {
                $tables = [];
                if (preg_match_all("/['\"`]([^'\"`]+)['\"`]/", $inMatch[1], $nameMatches)) {
                    $tables = $nameMatches[1];
                }
            }
            return $this->postgresTableSizeRewrite('public', $tables);
        }

        // WooCommerce System Status database table size query.
        if (preg_match('/table_name\s+AS\s+[\'\"]name[\'\"].*?FROM\s+information_schema\.TABLES/is', $sql)) {
            return "SELECT c.relname AS \"name\", 'Postgres' AS \"engine\", " .
                "round((pg_relation_size(c.oid)::numeric / 1024 / 1024), 2) AS \"data\", " .
                "round((pg_indexes_size(c.oid)::numeric / 1024 / 1024), 2) AS \"index\" " .
                "FROM pg_class c JOIN pg_namespace n ON c.relnamespace = n.oid " .
                "WHERE c.relkind = 'r' AND n.nspname = current_schema() " .
                'ORDER BY "name" ASC';
        }

        // WordPress core wp_version_check() checks for MyISAM tables.
        if (false !== strpos($sql, 'SELECT TABLE_NAME FROM information_schema.TABLES')) {
            return 'SELECT NULL::text AS table_name WHERE false';
        }

        throw new PG4WPUnsupportedSqlException("Unsupported call to information_schema, this probably won't work correctly and needs to be specifically handled, open a github issue with the SQL");
    }

    private function rewriteMySQLFunctions(string $sql): string
    {
        global $wpdb;

        $sql = SQLRewriteFunctions::rewriteScalarFunctions($sql);
        $sql = SQLRewriteUtils::rewriteCastTypes($sql);

        $sql = SQLRewriteUtils::transformCode($sql, static function (string $code): string {
            // MySQL implicitly coerces text meta values in numeric sorting.
            $code = preg_replace(
                '/((?:\w+\.)?(?:meta_value|option_value))\s*\+\s*0\b/i',
                'CAST($1 AS INTEGER)',
                $code
            );
            // MySQL COLLATE names differ from PostgreSQL collations.
            $code = preg_replace('/\s+COLLATE\s+\w+/i', '', $code);
            // MySQL REGEXP/RLIKE is case-insensitive with the default collation.
            $code = preg_replace('/\bNOT\s+REGEXP\b/i', '!~*', $code);
            $code = preg_replace('/\bNOT\s+RLIKE\b/i', '!~*', $code);
            $code = preg_replace('/\bREGEXP\b/i', '~*', $code);
            $code = preg_replace('/\bRLIKE\b/i', '~*', $code);
            // MySQL LIKE is case-insensitive by default.
            $code = preg_replace('/\bNOT\s+LIKE\b/i', 'NOT ILIKE', $code);
            $code = preg_replace('/\bLIKE\b/i', 'ILIKE', $code);
            $code = preg_replace('/\bUTC_TIMESTAMP\s*(\(\s*\))?/i', "CURRENT_TIMESTAMP AT TIME ZONE 'UTC'", $code);
            $code = preg_replace('/\bCURDATE\s*\(\s*\)/i', 'CURRENT_DATE', $code);
            $code = preg_replace('/\bCURTIME\s*\(\s*\)/i', 'CURRENT_TIME', $code);
            return preg_replace('/@@(?:SESSION\.)?sql_mode\b/i', "''", $code);
        });

        $sql = SQLRewriteUtils::convertLimitSyntax($sql);
        $sql = $this->ensureGroupByOrAggregate($sql);

        $sql = $this->addAliasesToUnnamedCountColumns($sql);
        $sql = $this->rewriteCaseExistsToInteger($sql);
        $sql = $this->rewriteCaseWhenNumericConditions($sql);

        $sql = str_replace(
            [
                self::ORDER_BY . ' post_date DESC',
                self::ORDER_BY . ' post_date ASC',
            ],
            [
                self::ORDER_BY . ' post_date DESC',
                self::ORDER_BY . ' post_date ASC',
            ],
            $sql
        );

        $curryear = date('Y');
        $sql = str_replace('FROM \'' . $curryear, 'FROM TIMESTAMP \'' . $curryear, $sql);

        if (isset($wpdb) && is_object($wpdb) && isset($wpdb->prefix)) {
            $sql = str_replace(
                [
                    self::GROUP_BY_PREFIX . $wpdb->prefix . 'posts.ID',
                    self::GROUP_BY_PREFIX . $wpdb->prefix . 'posts."ID"',
                ],
                '',
                $sql
            );
        }

        return $sql;
    }

    /**
     * Handle the WordPress specific comments and paging tweaks applied at the end of a query rewrite.
     */
    private function rewriteRowExpressions(string $sql): string
    {
        global $wpdb;

        // INDEXES are not yet supported
        if (false !== strpos($sql, 'USE INDEX (comment_date_gmt)')) {
            $sql = str_replace('USE INDEX (comment_date_gmt)', '', $sql);
        }

        // HB : timestamp fix for permalinks
        $sql = str_replace('post_date_gmt > 1970', 'post_date_gmt > to_timestamp (\'1970\')', $sql);

        // Akismet sometimes doesn't write 'comment_ID' with 'ID' in capitals where needed ...
        if (isset($wpdb) && is_object($wpdb) && !empty($wpdb->comments) && false !== strpos($sql, $wpdb->comments)) {
            $sql = str_replace(' comment_id ', ' comment_ID ', $sql);
        }

        // MySQL supports strings as names, PostgreSQL needs identifiers.
        $pattern = '/\) AS \'([^\']+)\'/';

        return preg_replace($pattern, ') AS "$1"', $sql);
    }

    /**
     * MySQL treats a HAVING clause without GROUP BY like WHERE.
     */
    private function normalizeHavingClause(string $sql): string
    {
        if (false === stripos($sql, 'HAVING') || false !== stripos($sql, self::GROUP_BY)) {
            return $sql;
        }

        if (false === stripos($sql, 'WHERE')) {
            return preg_replace('/\bHAVING\b/i', 'WHERE', $sql, 1);
        }

        $pattern = '/WHERE\s+(.*)\s+HAVING\s+(.*)(\s*(?:ORDER|LIMIT|PROCEDURE|INTO|FOR|LOCK|$))/is';

        return preg_replace($pattern, 'WHERE ($1) AND ($2) $3', $sql);
    }

    /**
     * Add numeric aliases (count0, count1, ...) only to top-level SELECT
     * expressions that are an unaliased COUNT(...). Older code used a broad
     * regex that could span subqueries and corrupt unrelated aggregate columns.
     */
    private function addAliasesToUnnamedCountColumns(string $sql): string
    {
        $selectStart = stripos($sql, 'SELECT');
        $fromPos = $selectStart === false ? null : SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $selectStart + 6);
        if ($selectStart === false || $fromPos === null) {
            return $sql;
        }
        $selectList = substr($sql, $selectStart + 6, $fromPos - $selectStart - 6);
        $leadingSelect = substr($selectList, 0, strspn($selectList, self::WHITESPACE));
        $trailingSelect = substr($selectList, strlen(rtrim($selectList)));
        $items = SQLRewriteUtils::splitTopLevel(trim($selectList), ',');
        $changed = false;
        $countIndex = 0;
        $lastIndex = count($items) - 1;
        foreach ($items as $i => $item) {
            $raw = trim($item);
            if ($i >= $lastIndex) {
                continue;
            }
            if (!preg_match('/^COUNT\s*\(/i', $raw) || preg_match('/\s+AS\s+/i', $raw)) {
                continue;
            }
            if (!preg_match('/\)\s*$/', $raw)) {
                continue;
            }
            $items[$i] = $raw . ' AS count' . $countIndex;
            $countIndex++;
            $changed = true;
        }
        if (!$changed) {
            return $sql;
        }
        $newSelectList = $leadingSelect . implode(', ', array_map('trim', $items)) . $trailingSelect;
        return substr_replace($sql, $newSelectList, $selectStart + 6, $fromPos - $selectStart - 6);
    }

    /**
     * MySQL EXISTS(...) returns 0 or 1 and can be used as a CASE result value.
     * PostgreSQL EXISTS returns boolean, so convert it where it is returned from
     * a THEN/ELSE branch.
     */
    private function rewriteCaseExistsToInteger(string $sql): string
    {
        return preg_replace_callback(
            '/\b(THEN|ELSE)(\s+)EXISTS\s*((\((?:[^()]++|(?3))*\)))/i',
            function (array $m) {
                return $m[1] . $m[2] . '(CASE WHEN EXISTS' . $m[3] . ' THEN 1 ELSE 0 END)';
            },
            $sql
        );
    }

    /**
     * MySQL allows an integer expression (for example a nested CASE returning
     * 1/0) as a CASE WHEN condition. PostgreSQL requires a boolean condition.
     */
    private function rewriteCaseWhenNumericConditions(string $sql): string
    {
        $offset = 0;
        while (preg_match('/\bCASE\s+WHEN\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $open = $m[0][1] + strlen($m[0][0]) - 1;
            $close = SQLRewriteUtils::findMatchingParenPosition($sql, $open);
            if ($close === null) {
                $offset = $open + 1;
                continue;
            }
            $inner = substr($sql, $open + 1, $close - $open - 1);
            $after = ltrim(substr($sql, $close + 1));
            $isNumericCase = preg_match('/^\s*CASE\b/i', $inner) === 1;
            $followedByThen = preg_match('/^THEN\b/i', $after) === 1;
            if (!$isNumericCase || !$followedByThen) {
                $offset = $close + 1;
                continue;
            }
            $replacement = '(' . trim($inner) . ' <> 0)';
            $sql = substr($sql, 0, $open) . $replacement . substr($sql, $close + 1);
            $offset = $open + strlen($replacement);
        }
        return $sql;
    }

    protected function ensureOrderByInSelect(string $sql): string
    {
        $selectEnd = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', 0);
        $selectStart = strpos($sql, 'SELECT');
        if ($selectEnd === null || $selectStart === false) {
            return $sql;
        }

        $rawSelect = substr($sql, $selectStart + 6, $selectEnd - $selectStart - 6);
        preg_match('/^(\s*)(.*?)(\s*)$/s', $rawSelect, $wm);
        $leading = $wm[1] ?? ' ';
        $trailing = $wm[3] ?? ' ';
        $selectClause = $wm[2] ?? trim($rawSelect);
        $result = $sql;
        // PostgreSQL only requires ORDER BY expressions to appear in the SELECT
        // list for SELECT DISTINCT. For normal queries, adding columns changes
        // the result shape and breaks callers that expect the MySQL columns.
        if (strpos($selectClause, '*') === false && preg_match('/^\s*DISTINCT\b/i', $selectClause)) {
            $orderClause = SQLRewriteUtils::extractTopLevelClause($sql, self::ORDER_BY, ['LIMIT', 'PROCEDURE', 'INTO', 'FOR', 'LOCK']);
            if ($orderClause !== null) {
                $modified = false;
                $selectClause = $this->appendMissingColumns($selectClause, $orderClause, $modified);
                if ($modified) {
                    $replacement = $leading . trim($selectClause) . $trailing;
                    $result = substr_replace($sql, $replacement, $selectStart + 6, $selectEnd - $selectStart - 6);
                }
            }
        }

        return $result;
    }

    private function appendMissingColumns(string $selectClause, string $clause, bool &$modified): string
    {
        foreach (SQLRewriteUtils::splitTopLevel($clause, ',') as $col) {
            $col = trim($col);
            if ($col === '') {
                continue;
            }
            // Keep only the expression part of "expr [ASC|DESC]".
            $expr = preg_replace('/\s+(ASC|DESC)(\s+NULLS\s+(FIRST|LAST))?\s*$/i', '', $col);
            $expr = trim($expr);
            if ($expr === '' || preg_match('/^\d+$/', $expr)) {
                continue;
            }
            $selectedExpressions = array_map(static function ($item) {
                $item = preg_replace(self::ALIAS_STRIP_PATTERN, '', trim($item));
                $item = preg_replace('/^DISTINCT\s+/i', '', trim($item));
                return preg_replace(self::SPACE_PATTERN, ' ', trim($item));
            }, SQLRewriteUtils::splitTopLevel($selectClause, ','));
            $normExpr = preg_replace(self::SPACE_PATTERN, ' ', trim($expr));
            $already = false;
            foreach ($selectedExpressions as $selected) {
                if (strcasecmp($selected, $normExpr) === 0) {
                    $already = true;
                    break;
                }
            }
            if (!$already) {
                $selectClause .= ', ' . $expr;
                $modified = true;
            }
        }

        return $selectClause;
    }

    /**
     * MySQL without ONLY_FULL_GROUP_BY allows selecting columns that are not in
     * GROUP BY. PostgreSQL rejects them. Wrap such select expressions in MAX()
     * so the grouping cardinality stays the same and representative values are
     * returned, as MySQL does for non-strict GROUP BY.
     */
    private function wrapNonAggregatedSelectColumns(string $sql): string
    {
        $selectStart = stripos($sql, 'SELECT');
        $selectEnd = $selectStart === false ? null : SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $selectStart + 6);
        if ($selectStart === false || $selectEnd === null) {
            return $sql;
        }
        $groupPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, self::GROUP_BY, $selectEnd);
        $selectList = substr($sql, $selectStart + 6, $selectEnd - $selectStart - 6);
        if ($groupPos === null || $this->hasSelectWildcard($selectList)) {
            return $sql;
        }
        $groupStart = $groupPos + strlen(self::GROUP_BY) + 1;
        $groupEnd = strlen($sql);
        foreach (['HAVING', self::ORDER_BY, 'LIMIT', 'PROCEDURE', 'INTO', 'FOR', 'LOCK'] as $keyword) {
            $pos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, $keyword, $groupStart);
            if ($pos !== null && $pos < $groupEnd) {
                $groupEnd = $pos;
            }
        }
        $groupList = substr($sql, $groupStart, $groupEnd - $groupStart);
        $groupItems = [];
        foreach (SQLRewriteUtils::splitTopLevel($groupList, ',') as $groupItem) {
            $normalizedGroupItem = rtrim(trim($groupItem), "; \t\n\r");
            $groupItems[] = preg_replace(self::SPACE_PATTERN, ' ', trim($normalizedGroupItem));
        }
        $result = $sql;
        if (!empty($groupItems)) {
            $changed = false;
            $newSelectItems = [];
            $rawItems = array_filter(array_map('trim', SQLRewriteUtils::splitTopLevel($selectList, ',')), 'strlen');
            foreach ($rawItems as $rawItem) {
                $newSelectItems[] = $this->wrapNonAggregatedSelectItem($rawItem, $groupItems, $changed);
            }
            if ($changed) {
                $leading = substr($selectList, 0, strspn($selectList, self::WHITESPACE));
                $trailing = substr($selectList, strlen(rtrim($selectList)));
                $replacement = $leading . implode(', ', $newSelectItems) . $trailing;
                $result = substr_replace($sql, $replacement, $selectStart + 6, $selectEnd - $selectStart - 6);
            }
        }
        return $result;
    }

    private function hasSelectWildcard(string $selectList): bool
    {
        foreach (SQLRewriteUtils::splitTopLevel($selectList, ',') as $item) {
            $item = trim($item);
            if ($item === '*' || preg_match('/^[\w`"]+\.\*$/', $item) === 1) {
                return true;
            }
        }
        return false;
    }

    private function wrapNonAggregatedSelectItem(string $rawItem, array $groupItems, bool &$changed): string
    {
        $rawItem = trim(rtrim(trim($rawItem), "; \t\n\r"));
        $base = $rawItem;
        $alias = null;
        if (preg_match(self::ALIAS_PATTERN, $rawItem, $match)) {
            $base = trim($match[1]);
            $alias = trim($match[2], "`\"'");
        }
        $normBase = preg_replace(self::SPACE_PATTERN, ' ', $base);
        $isAggregate = preg_match(self::AGGREGATE_PATTERN, $base) === 1;
        $isConstant = preg_match(self::NUMBER_PATTERN, $normBase) === 1 || preg_match("/^'(?:[^']|'')*'$/u", $normBase) === 1;
        $covered = $isConstant;
        foreach ($groupItems as $groupItem) {
            $groupAlias = trim($groupItem, "`\"'");
            if (!$isConstant && (strcasecmp($groupItem, $normBase) === 0 || ($alias !== null && strcasecmp($groupAlias, $alias) === 0))) {
                $covered = true;
                break;
            }
        }
        $result = $rawItem;
        if (!$isAggregate && !$covered) {
            $result = $this->wrapExpressionWithMax($rawItem);
            $changed = true;
        }
        return $result;
    }

    private function wrapExpressionWithMax(string $rawItem): string
    {
        $base = trim($rawItem);
        $alias = null;
        if (preg_match(self::ALIAS_PATTERN, $base, $match)) {
            $base = trim($match[1]);
            $alias = trim($match[2], "`\"'");
        }
        $wrapped = 'MAX(' . $base . ')';
        if ($alias !== null) {
            $wrapped .= ' AS "' . $alias . '"';
        }
        return $wrapped;
    }

    protected function ensureGroupByOrAggregate(string $sql): string
    {
        $selectStart = stripos($sql, 'SELECT');
        $fromPos = $selectStart === false ? null : SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $selectStart + 6);
        $result = $sql;
        if ($selectStart !== false && $fromPos !== null) {
            $rawSelectClause = substr($sql, $selectStart + 6, $fromPos - $selectStart - 6);
            $selectClause = trim($rawSelectClause);
            $hasGroup = SQLRewriteUtils::findTopLevelKeywordPosition($sql, self::GROUP_BY, 0) !== null;
            $skip = $selectClause === '' || $hasGroup || strpos($sql, '@@') !== false || stripos($selectClause, 'DISTINCT') === 0;
            if (!$skip) {
                $columns = array_map('trim', SQLRewriteUtils::splitTopLevel($selectClause, ','));
                [$hasAggregate, $plainColumns, $expressionColumns] = $this->classifyAggregateColumns($columns);
                if ($hasAggregate && (!empty($plainColumns) || !empty($expressionColumns))) {
                    $result = $this->applyAggregateGrouping($sql, $columns, $plainColumns, $expressionColumns, $selectStart, $fromPos);
                }
            }
        }
        return $result;
    }

    private function applyAggregateGrouping(string $sql, array $columns, array $plainColumns, array $expressionColumns, int $selectStart, int $fromPos): string
    {
        $rawSelectClause = substr($sql, $selectStart + 6, $fromPos - $selectStart - 6);
        $leadingSelect = substr($rawSelectClause, 0, strspn($rawSelectClause, self::WHITESPACE));
        $trailingSelect = substr($rawSelectClause, strlen(rtrim($rawSelectClause)));
        $result = $sql;

        // Expressions such as COALESCE(subquery_column, 0) are representative
        // values from a joined row, not grouping keys. Wrap them in MAX() so
        // the query stays one aggregate row.
        if (!empty($expressionColumns)) {
            $wrappedItems = [];
            foreach ($columns as $column) {
                $wrappedItems[] = in_array($column, $expressionColumns, true)
                    ? $this->wrapExpressionWithMax(trim($column))
                    : $column;
            }
            $newSelectList = $leadingSelect . implode(', ', array_map('trim', $wrappedItems)) . $trailingSelect;
            $result = substr_replace($sql, $newSelectList, $selectStart + 6, $fromPos - $selectStart - 6);
        }

        if (!empty($plainColumns)) {
            // Group by plain non-aggregate columns, without aliases (legacy WordPress
            // compatibility for SELECT COUNT(...), username FROM users).
            $groupColumns = [];
            foreach ($plainColumns as $column) {
                $expr = preg_replace(self::ALIAS_STRIP_PATTERN, '', $column);
                $groupColumns[] = trim(preg_replace(self::IMPLICIT_ALIAS_PATTERN, '', $expr));
            }
            $insertBefore = SQLRewriteUtils::firstTopLevelKeywordPosition(
                $result,
                ['HAVING', self::ORDER_BY, 'LIMIT', 'PROCEDURE', 'INTO', 'FOR', 'LOCK']
            );
            $groupSql = self::GROUP_BY_PREFIX . implode(', ', $groupColumns);
            $result = $insertBefore === null
                ? rtrim($result) . ' ' . $groupSql
                : rtrim(substr($result, 0, $insertBefore)) . ' ' . $groupSql . ' ' . ltrim(substr($result, $insertBefore));
        }
        return $result;
    }

    /**
     * @return array{0:bool,1:string[],2:string[]}
     */
    private function classifyAggregateColumns(array $columns): array
    {
        $hasAggregate = false;
        $plainColumns = [];
        $expressionColumns = [];
        foreach ($columns as $col) {
            if ($col === '' || $col === '*') {
                continue;
            }
            if (preg_match(self::AGGREGATE_PATTERN, $col)) {
                $hasAggregate = true;
                continue;
            }
            $expr = preg_replace(self::ALIAS_STRIP_PATTERN, '', $col);
            $expr = trim(preg_replace(self::IMPLICIT_ALIAS_PATTERN, '', $expr));
            if (preg_match('/^[\w.`"]+$/', $expr)) {
                $plainColumns[] = $expr;
            } else {
                $expressionColumns[] = $col;
            }
        }
        return [$hasAggregate, $plainColumns, $expressionColumns];
    }

    protected function postgresTableSizeRewrite($schema = 'public', ?array $tableNames = null)
    {
        global $wpdb;
        $prefix = (isset($wpdb) && is_object($wpdb) && isset($wpdb->prefix)) ? $wpdb->prefix : 'wp_';
        $names = $tableNames;
        if (empty($names)) {
            $names = [];
            foreach (['comments', 'options', 'posts', 'terms', 'users'] as $suffix) {
                $names[] = $prefix . $suffix;
            }
        }
        $tables = [];
        foreach ($names as $name) {
            $tables[] = "'" . str_replace("'", "''", (string) $name) . "'";
        }
        $tableList = implode(', ', $tables);
        $schema = str_replace("'", "''", $schema);
        return <<<SQL
        SELECT
            C.relname AS "table",
            S.n_live_tup AS "rows",
            pg_total_relation_size(C.oid) AS "bytes"
        FROM pg_class C
        LEFT JOIN pg_namespace N ON (N.oid = C.relnamespace)
        INNER JOIN pg_stat_user_tables S ON (S.relid = C.oid)
        WHERE N.nspname = '$schema' AND
            C.relname IN ($tableList)
        GROUP BY C.relname, pg_total_relation_size(C.oid), S.n_live_tup
        SQL;
    }
}
