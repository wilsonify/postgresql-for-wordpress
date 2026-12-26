<?php

class SelectSQLRewriter extends AbstractSQLRewriter
{
    private const GROUP_BY_PREFIX = 'GROUP BY ';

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

        $sql = $this->quoteCoreTableIdColumns($sql);
        $sql = $this->normalizeSingleQuotedAliases($sql);
        $sql = $this->stripCalcFoundRows($sql);

        if (false !== strpos($sql, 'FOUND_ROWS()')) {
            $sql = $this->rewriteFoundRows();
        }

        $sql = $this->rewriteMySQLFunctions($sql);
        $sql = $this->ensureOrderByInSelect($sql);
        $sql = $this->wrapNonAggregatedSelectColumns($sql);
        $sql = $this->stripAggregateOnlyOrderBy($sql);
        $sql = $this->normalizeHavingClause($sql);
        $sql = $this->rewriteIntegerBooleans($sql);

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
        if ($selectStart === false) {
            return $sql;
        }
        $selectEnd = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $selectStart + 6);
        if ($selectEnd === null) {
            return $sql;
        }
        if (SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'GROUP BY', $selectEnd) !== null) {
            return $sql;
        }
        $selectList = substr($sql, $selectStart + 6, $selectEnd - $selectStart - 6);
        $expressions = SQLRewriteUtils::splitTopLevel($selectList, ',');
        if (empty($expressions)) {
            return $sql;
        }
        foreach ($expressions as $expression) {
            if (!preg_match('/\b(COUNT|SUM|AVG|MIN|MAX)\s*\(/i', $expression)) {
                return $sql;
            }
        }
        $orderPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'ORDER BY', $selectEnd);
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

    /**
     * WordPress wp_posts and wp_users use an uppercase ID column. WooCommerce
     * reports sometimes reference it as posts.id / users.id in lowercase,
     * which MySQL resolves case-insensitively but PostgreSQL folds to id.
     */
    private function quoteCoreTableIdColumns(string $sql): string
    {
        global $wpdb;
        $postsTable = (isset($wpdb) && is_object($wpdb) && !empty($wpdb->posts)) ? $wpdb->posts : ($wpdb->prefix ?? 'wp_') . 'posts';
        $usersTable = (isset($wpdb) && is_object($wpdb) && !empty($wpdb->users)) ? $wpdb->users : ($wpdb->prefix ?? 'wp_') . 'users';

        foreach ([$postsTable, $usersTable] as $table) {
            $pattern = '/(?:FROM|JOIN)\s+`?' . preg_quote($table, '/') . '`?(?:\s+(?:AS\s+)?`?([a-zA-Z0-9_]+)`?)?/i';
            if (!preg_match_all($pattern, $sql, $matches)) {
                continue;
            }
            $aliases = [];
            foreach ($matches[1] as $index => $alias) {
                if ($alias === '') {
                    $alias = $table;
                }
                if (in_array(strtoupper($alias), ['ON', 'WHERE', 'JOIN', 'LEFT', 'RIGHT', 'INNER', 'OUTER', 'CROSS', 'SET', 'GROUP', 'ORDER', 'LIMIT', 'USING'], true)) {
                    $alias = $table;
                }
                $aliases[$alias] = true;
            }
            foreach (array_keys($aliases) as $alias) {
                $sql = preg_replace('/\b' . preg_quote($alias, '/') . '\.id\b/i', $alias . '."ID"', $sql);
            }
        }

        return $sql;
    }

    /**
     * MySQL accepts string literals as column aliases (AS 'name'); PostgreSQL
     * needs identifiers (AS "name").
     */
    private function normalizeSingleQuotedAliases(string $sql): string
    {
        return preg_replace('/\bAS\s+\'([^\']+)\'/i', 'AS "$1"', $sql);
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
        $sql = $GLOBALS['pg4wp_numrows_query'] ?? '';
        if ($sql === '') {
            return 'SELECT 0';
        }

        $sql = preg_replace('/\s+LIMIT\s+\d+(\s*,\s*\d+)?/i', '', $sql);
        $sql = preg_replace('/\s+ORDER\s+BY\s+.+END\),[^)]+/is', '', $sql);
        $sql = preg_replace('/\s+ORDER\s+BY\s+[^)]+/i', '', $sql);

        return preg_replace('/SELECT\s+.*?\s+FROM\s+/is', 'SELECT COUNT(*) FROM ', $sql, 1);
    }

    private function rewriteInformationSchema(string $sql): string
    {
        // WordPress Site Health database size query.
        if (false !== strpos($sql, "SELECT TABLE_NAME AS 'table', TABLE_ROWS AS 'rows', SUM(data_length + index_length)")) {
            return $this->postgresTableSizeRewrite();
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

        $sql = $this->rewriteScalarFunctions($sql);

        // MySQL SUM/AVG over text meta values coerces the strings to numbers.
        $sql = preg_replace_callback('/\b(SUM|AVG)\s*\(\s*(DISTINCT\s+)?([^()]*(?:meta_value|option_value)[^()]*)\)/i', function ($m) {
            $distinct = !empty($m[2]) ? 'DISTINCT ' : '';
            return $m[1] . '(' . $distinct . 'CAST(' . trim($m[3]) . ' AS DOUBLE PRECISION))';
        }, $sql);

        $sql = preg_replace('/([a-zA-Z0-9_]+)\.meta_value\s*\+\s*0/i', 'CAST($1.meta_value AS INTEGER)', $sql);
        $sql = preg_replace('/(?<![a-zA-Z0-9_.])meta_value\s*\+\s*0/i', 'CAST(meta_value AS INTEGER)', $sql);

        // MySQL supports COLLATE clauses on string literals and columns. PostgreSQL
        // collation names differ and the actual comparison behaviour is handled by
        // ILIKE for MySQL's default case-insensitive collation.
        $sql = preg_replace('/\s+COLLATE\s+[A-Za-z0-9_]+/i', '', $sql);

        // Casts and conversions, including CAST(... AS BINARY/CHAR/SIGNED).
        $sql = SQLRewriteUtils::rewriteCastTypes($sql);

        // MySQL REGEXP/RLIKE is case-insensitive with the default collation.
        $sql = preg_replace('/\bNOT\s+REGEXP\b/i', '!~*', $sql);
        $sql = preg_replace('/\bNOT\s+RLIKE\b/i', '!~*', $sql);
        $sql = preg_replace('/\bREGEXP\b/i', '~*', $sql);
        $sql = preg_replace('/\bRLIKE\b/i', '~*', $sql);

        // MySQL LIKE is case-insensitive by default.
        $sql = preg_replace('/\bNOT\s+LIKE\b/i', 'NOT ILIKE', $sql);
        $sql = preg_replace('/\bLIKE\b/i', 'ILIKE', $sql);

        $sql = preg_replace('/\bBINARY\s+([a-zA-Z0-9_.`"]+)/i', 'CAST($1 AS TEXT)', $sql);
        $sql = preg_replace('/@@(?:SESSION\.)?sql_mode\b/i', "''", $sql);
        $sql = preg_replace('/\bUTC_TIMESTAMP\s*\(\s*\)/i', "CURRENT_TIMESTAMP AT TIME ZONE 'UTC'", $sql);
        $sql = preg_replace('/\bCURDATE\s*\(\s*\)/i', 'CURRENT_DATE', $sql);
        $sql = preg_replace('/\bCURTIME\s*\(\s*\)/i', 'CURRENT_TIME', $sql);

        $sql = $this->convertToPostgresLimitSyntax($sql);
        $sql = $this->ensureGroupByOrAggregate($sql);

        $sql = $this->addAliasesToUnnamedCountColumns($sql);
        $sql = $this->rewriteCaseExistsToInteger($sql);
        $sql = $this->rewriteCaseWhenNumericConditions($sql);

        $sql = str_replace(
            [
                'ORDER BY post_date DESC',
                'ORDER BY post_date ASC',
            ],
            [
                'ORDER BY post_date DESC',
                'ORDER BY post_date ASC',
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

    private function rewriteScalarFunctions(string $sql): string
    {
        // IF(cond, a, b) -> CASE WHEN cond THEN a ELSE b END.
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'IF', function (string $raw, array $args) {
            if (count($args) !== 3) {
                return null;
            }
            return '(CASE WHEN ' . trim($args[0]) . ' THEN ' . trim($args[1]) . ' ELSE ' . trim($args[2]) . ' END)';
        });

        // MySQL IFNULL -> PostgreSQL COALESCE.
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'IFNULL', function (string $raw, array $args) {
            if (count($args) !== 2) {
                return null;
            }
            return 'COALESCE(' . trim($args[0]) . ', ' . trim($args[1]) . ')';
        });

        // LAST_INSERT_ID() -> lastval(). pg4wp also tracks insert IDs in the driver.
        $sql = preg_replace('/\bLAST_INSERT_ID\s*\(\s*\)/i', 'lastval()', $sql);

        // MySQL date-part functions. PostgreSQL uses EXTRACT for these.
        $dateParts = [
            'YEAR' => 'YEAR',
            'MONTH' => 'MONTH',
            'DAY' => 'DAY',
            'DAYOFMONTH' => 'DAY',
            'HOUR' => 'HOUR',
            'MINUTE' => 'MINUTE',
            'SECOND' => 'SECOND',
            'QUARTER' => 'QUARTER',
            'WEEK' => 'WEEK',
            'DAYOFYEAR' => 'DOY',
        ];
        foreach ($dateParts as $mysqlFunc => $pgPart) {
            $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, $mysqlFunc, function (string $raw, array $args) use ($pgPart) {
                if (count($args) !== 1) {
                    return null;
                }
                return 'EXTRACT(' . $pgPart . ' FROM ' . trim($args[0]) . ')';
            });
        }
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'DAYOFWEEK', function (string $raw, array $args) {
            if (count($args) !== 1) {
                return null;
            }
            return '(EXTRACT(DOW FROM ' . trim($args[0]) . ')::integer + 1)';
        });
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'MONTHNAME', function (string $raw, array $args) {
            if (count($args) !== 1) {
                return null;
            }
            return "trim(to_char(" . trim($args[0]) . ", 'Month'))";
        });
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'DATE', function (string $raw, array $args) {
            if (count($args) !== 1) {
                return null;
            }
            return 'CAST(' . trim($args[0]) . ' AS date)';
        });

        // FIELD(value, a, b, c) -> CASE value WHEN a THEN 1 ...
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'FIELD', function (string $raw, array $args) {
            if (count($args) < 2) {
                return null;
            }
            $value = trim(array_shift($args));
            $case = 'CASE ' . $value;
            foreach ($args as $i => $arg) {
                $case .= ' WHEN ' . trim($arg) . ' THEN ' . ($i + 1);
            }
            return $case . ' ELSE 0 END';
        });

        // FIND_IN_SET(value, comma_list)
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'FIND_IN_SET', function (string $raw, array $args) {
            if (count($args) !== 2) {
                return null;
            }
            return '(' . trim($args[0]) . ' = ANY(string_to_array(' . trim($args[1]) . ', \',\')))';
        });

        // LOCATE(substr, str[, pos]) and INSTR(str, substr).
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'LOCATE', function (string $raw, array $args) {
            if (count($args) === 2) {
                return 'strpos(' . trim($args[1]) . ', ' . trim($args[0]) . ')';
            }
            if (count($args) === 3) {
                return '(strpos(substr(' . trim($args[1]) . ', ' . trim($args[2]) . '), ' . trim($args[0]) . ') + NULLIF(' . trim($args[2]) . ' - 1, 0))';
            }
            return null;
        });
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'INSTR', function (string $raw, array $args) {
            if (count($args) !== 2) {
                return null;
            }
            return 'strpos(' . trim($args[0]) . ', ' . trim($args[1]) . ')';
        });

        // GROUP_CONCAT([DISTINCT] expr [ORDER BY ...] [SEPARATOR sep]).
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'GROUP_CONCAT', function (string $raw, array $args) {
            $inner = trim($raw);
            $separator = "','";
            if (preg_match('/\s+SEPARATOR\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")$/i', $inner, $m)) {
                $separator = $m[1];
                $inner = trim(substr($inner, 0, -strlen($m[0])));
            }
            $order = '';
            if (preg_match('/^(.*?)\s+(ORDER\s+BY\s+.+)$/is', $inner, $m)) {
                $inner = trim($m[1]);
                $order = ' ' . trim($m[2]);
            }
            $distinct = '';
            if (preg_match('/^DISTINCT\s+(.+)$/is', $inner, $m)) {
                $distinct = 'DISTINCT ';
                $inner = trim($m[1]);
            }
            return 'string_agg(CAST(' . $inner . ' AS TEXT), ' . $separator . $order . ')';
        });

        // DATE_FORMAT(date, format) -> to_char(date, converted format).
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'DATE_FORMAT', function (string $raw, array $args) {
            if (count($args) !== 2) {
                return null;
            }
            $format = trim($args[1]);
            if (preg_match("/^'((?:[^']|'')*)'$/", $format, $m)) {
                $format = "'" . str_replace("'", "''", SQLRewriteUtils::mysqlDateFormatToPostgres(str_replace("''", "'", $m[1]))) . "'";
            }
            return 'to_char(' . trim($args[0]) . ', ' . $format . ')';
        });

        // FROM_UNIXTIME(unix_ts[, format]).
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'FROM_UNIXTIME', function (string $raw, array $args) {
            if (count($args) === 1) {
                return 'to_timestamp(' . trim($args[0]) . ')';
            }
            if (count($args) === 2) {
                $format = trim($args[1]);
                if (preg_match("/^'((?:[^']|'')*)'$/", $format, $m)) {
                    $format = "'" . str_replace("'", "''", SQLRewriteUtils::mysqlDateFormatToPostgres(str_replace("''", "'", $m[1]))) . "'";
                }
                return 'to_char(to_timestamp(' . trim($args[0]) . '), ' . $format . ')';
            }
            return null;
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'UNIX_TIMESTAMP', function (string $raw, array $args) {
            if (trim($raw) === '') {
                return "CAST(ROUND(EXTRACT(EPOCH FROM CURRENT_TIMESTAMP)) AS BIGINT)";
            }
            if (count($args) === 1) {
                return 'CAST(ROUND(EXTRACT(EPOCH FROM ' . trim($args[0]) . ')) AS BIGINT)';
            }
            return null;
        });

        // DATEDIFF(a, b).
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'DATEDIFF', function (string $raw, array $args) {
            if (count($args) !== 2) {
                return null;
            }
            return '((' . trim($args[0]) . ')::date - (' . trim($args[1]) . ')::date)';
        });

        // JSON_UNQUOTE(JSON_EXTRACT(doc, '$.path')) and JSON_EXTRACT.
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'JSON_UNQUOTE', function (string $raw, array $args) {
            if (count($args) !== 1) {
                return null;
            }
            return '(' . trim($args[0]) . ' #>> \'{}\')';
        });
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'JSON_EXTRACT', function (string $raw, array $args) {
            if (count($args) !== 2) {
                return null;
            }
            return 'jsonb_path_query_first((' . trim($args[0]) . ')::jsonb, ' . trim($args[1]) . '::jsonpath)';
        });

        // RAND([seed]) -> RANDOM().
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'RAND', function (string $raw, array $args) {
            return 'RANDOM()';
        });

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
        if (false === stripos($sql, 'HAVING') || false !== stripos($sql, 'GROUP BY')) {
            return $sql;
        }

        if (false === stripos($sql, 'WHERE')) {
            return preg_replace('/\bHAVING\b/i', 'WHERE', $sql, 1);
        }

        $pattern = '/WHERE\s+(.*?)\s+HAVING\s+(.*?)(\s*(?:ORDER|LIMIT|PROCEDURE|INTO|FOR|LOCK|$))/is';

        return preg_replace($pattern, 'WHERE ($1) AND ($2) $3', $sql);
    }

    /**
     * Translate MySQL integer booleans (WHERE 0, AND 0, ...) into PostgreSQL literals.
     */
    /**
     * Add numeric aliases (count0, count1, ...) only to top-level SELECT
     * expressions that are an unaliased COUNT(...). Older code used a broad
     * regex that could span subqueries and corrupt unrelated aggregate columns.
     */
    private function addAliasesToUnnamedCountColumns(string $sql): string
    {
        $selectStart = stripos($sql, 'SELECT');
        if ($selectStart === false) {
            return $sql;
        }
        $fromPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $selectStart + 6);
        if ($fromPos === null) {
            return $sql;
        }
        $selectList = substr($sql, $selectStart + 6, $fromPos - $selectStart - 6);
        $leadingSelect = substr($selectList, 0, strspn($selectList, " \t\n\r"));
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
            $depth = 0;
            $quote = null;
            $len = strlen($sql);
            $close = null;
            for ($i = $open; $i < $len; $i++) {
                $char = $sql[$i];
                if ($quote !== null) {
                    if ($char === $quote) {
                        if ($quote === "'" && $i + 1 < $len && $sql[$i + 1] === "'") {
                            $i++;
                            continue;
                        }
                        $quote = null;
                    }
                    continue;
                }
                if ($char === "'" || $char === '"' || $char === '`') {
                    $quote = $char;
                    continue;
                }
                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $close = $i;
                        break;
                    }
                }
            }
            if ($close === null) {
                $offset = $open + 1;
                continue;
            }
            $after = ltrim(substr($sql, $close + 1));
            if (!preg_match('/^THEN\b/i', $after)) {
                $offset = $close + 1;
                continue;
            }
            $inner = substr($sql, $open + 1, $close - $open - 1);
            if (!preg_match('/^\s*CASE\b/i', $inner)) {
                $offset = $close + 1;
                continue;
            }
            $replacement = '(' . trim($inner) . ' <> 0)';
            $sql = substr($sql, 0, $open) . $replacement . substr($sql, $close + 1);
            $offset = $open + strlen($replacement);
        }
        return $sql;
    }

    private function rewriteIntegerBooleans(string $sql): string
    {
        $pattern_after_where = '(?:\s*$|\s+(GROUP|HAVING|ORDER|LIMIT|PROCEDURE|INTO|FOR|LOCK))';
        $pattern = '/(WHERE\s+)0(\s+AND|\s+OR|' . $pattern_after_where . ')/i';
        $sql = preg_replace($pattern, '$1false$2', $sql);

        $pattern = '/(AND\s+|OR\s+)0(' . $pattern_after_where . ')/i';

        return preg_replace($pattern, '$1false$2', $sql);
    }

    protected function ensureOrderByInSelect(string $sql): string
    {
        $selectEnd = $this->findTopLevelKeyword($sql, 'FROM');
        if ($selectEnd === false) {
            return $sql;
        }
        $selectStart = strpos($sql, 'SELECT');
        if ($selectStart === false) {
            return $sql;
        }
        $rawSelect = substr($sql, $selectStart + 6, $selectEnd - $selectStart - 6);
        preg_match('/^(\s*)(.*?)(\s*)$/s', $rawSelect, $wm);
        $leading = $wm[1] ?? ' ';
        $trailing = $wm[3] ?? ' ';
        $selectClause = $wm[2] ?? trim($rawSelect);
        if (strpos($selectClause, '*') !== false) {
            return $sql;
        }

        $modified = false;
        // PostgreSQL only requires ORDER BY expressions to appear in the SELECT
        // list for SELECT DISTINCT. For normal queries, adding columns changes
        // the result shape and breaks callers that expect the MySQL columns.
        if (preg_match('/^\s*DISTINCT\b/i', $selectClause)) {
            $orderClause = SQLRewriteUtils::extractTopLevelClause($sql, 'ORDER BY', ['LIMIT', 'PROCEDURE', 'INTO', 'FOR', 'LOCK']);
            if ($orderClause !== null) {
                $selectClause = $this->appendMissingColumns($selectClause, $orderClause, $modified);
            }
        }

        if (!$modified) {
            return $sql;
        }

        $replacement = $leading . trim($selectClause) . $trailing;
        return substr_replace($sql, $replacement, $selectStart + 6, $selectEnd - $selectStart - 6);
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
            $selectedExpressions = array_map(function ($item) {
                $item = preg_replace('/\s+AS\s+[a-zA-Z0-9_`"]+\s*$/i', '', trim($item));
                $item = preg_replace('/^DISTINCT\s+/i', '', trim($item));
                return preg_replace('/\s+/', ' ', trim($item));
            }, SQLRewriteUtils::splitTopLevel($selectClause, ','));
            $normExpr = preg_replace('/\s+/', ' ', trim($expr));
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
        if ($selectStart === false) {
            return $sql;
        }
        $selectEnd = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', $selectStart + 6);
        if ($selectEnd === null) {
            return $sql;
        }
        $groupPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'GROUP BY', $selectEnd);
        if ($groupPos === null) {
            return $sql;
        }
        $selectList = substr($sql, $selectStart + 6, $selectEnd - $selectStart - 6);
        if (strpos($selectList, '*') !== false) {
            return $sql;
        }
        $groupStart = $groupPos + 8;
        $groupEnd = strlen($sql);
        foreach (['HAVING', 'ORDER BY', 'LIMIT', 'PROCEDURE', 'INTO', 'FOR', 'LOCK'] as $keyword) {
            $pos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, $keyword, $groupStart);
            if ($pos !== null && $pos < $groupEnd) {
                $groupEnd = $pos;
            }
        }
        $groupList = substr($sql, $groupStart, $groupEnd - $groupStart);
        $groupItems = [];
        foreach (SQLRewriteUtils::splitTopLevel($groupList, ',') as $groupItem) {
            $groupItems[] = preg_replace('/\s+/', ' ', trim($groupItem));
        }
        if (empty($groupItems)) {
            return $sql;
        }

        $changed = false;
        $newSelectItems = [];
        foreach (SQLRewriteUtils::splitTopLevel($selectList, ',') as $item) {
            $rawItem = trim($item);
            if ($rawItem === '') {
                continue;
            }
            $alias = null;
            $base = $rawItem;
            if (preg_match('/^(.*?)\s+AS\s+([a-zA-Z0-9_`"]+)\s*$/is', $rawItem, $am)) {
                $base = trim($am[1]);
                $alias = trim($am[2], '`"');
            }
            if (preg_match('/\b(COUNT|SUM|AVG|MIN|MAX)\s*\(/i', $base)) {
                $newSelectItems[] = $rawItem;
                continue;
            }
            $normBase = preg_replace('/\s+/', ' ', $base);
            $covered = false;
            foreach ($groupItems as $groupItem) {
                if (strcasecmp($groupItem, $normBase) === 0 || ($alias !== null && strcasecmp(trim($groupItem, '`"'), $alias) === 0)) {
                    $covered = true;
                    break;
                }
            }
            if ($covered) {
                $newSelectItems[] = $rawItem;
                continue;
            }
            // Skipping constants avoids unnecessary MAX() around literals.
            if (preg_match('/^[0-9]+(?:\.[0-9]+)?$/', $normBase) || preg_match("/^'(?:[^']|'')*'$/u", $normBase)) {
                $newSelectItems[] = $rawItem;
                continue;
            }
            $wrapped = 'MAX(' . $base . ')';
            if ($alias !== null) {
                $wrapped .= ' AS "' . $alias . '"';
            }
            $newSelectItems[] = $wrapped;
            $changed = true;
        }
        if (!$changed) {
            return $sql;
        }

        $leading = substr($selectList, 0, strspn($selectList, " \t\n\r"));
        $trailing = substr($selectList, strlen(rtrim($selectList)));
        $replacement = $leading . implode(', ', $newSelectItems) . $trailing;
        return substr_replace($sql, $replacement, $selectStart + 6, $selectEnd - $selectStart - 6);
    }

    protected function ensureGroupByOrAggregate(string $sql): string
    {
        $selectStart = stripos($sql, 'SELECT');
        $fromPos = $this->findTopLevelKeyword($sql, 'FROM');
        if ($selectStart === false || $fromPos === false) {
            return $sql;
        }
        if ($this->findTopLevelKeyword($sql, 'GROUP BY') !== false || strpos($sql, '@@') !== false) {
            return $sql;
        }
        $rawSelectClause = substr($sql, $selectStart + 6, $fromPos - $selectStart - 6);
        $leadingSelect = substr($rawSelectClause, 0, strspn($rawSelectClause, " \t\n\r"));
        $trailingSelect = substr($rawSelectClause, strlen(rtrim($rawSelectClause)));
        $selectClause = trim($rawSelectClause);
        if (stripos($selectClause, 'DISTINCT') === 0) {
            return $sql;
        }
        $columns = array_map('trim', SQLRewriteUtils::splitTopLevel($selectClause, ','));
        $aggregateColumns = [];
        $nonAggregateColumns = [];
        $aggregateColumns = [];
        $plainNonAggregateColumns = [];
        $expressionNonAggregateColumns = [];
        foreach ($columns as $col) {
            if ($col === '' || $col === '*') {
                continue;
            }
            if (preg_match('/\b(COUNT|SUM|AVG|MIN|MAX)\s*\(/i', $col)) {
                $aggregateColumns[] = $col;
                continue;
            }
            $expr = preg_replace('/\s+AS\s+[a-zA-Z0-9_`"\']+\s*$/i', '', trim($col));
            $expr = preg_replace('/\s+[a-zA-Z0-9_`"\']+\s*$/', '', $expr);
            $expr = trim($expr);
            if (preg_match('/^[a-zA-Z0-9_.`"]+$/', $expr)) {
                $plainNonAggregateColumns[] = $expr;
            } else {
                $expressionNonAggregateColumns[] = $col;
            }
        }
        if (empty($aggregateColumns) || (empty($plainNonAggregateColumns) && empty($expressionNonAggregateColumns))) {
            return $sql;
        }

        // Expressions such as COALESCE(subquery_column, 0) are representative
        // values from a joined row, not grouping keys. Wrap them in MAX() so the
        // query stays one aggregate row instead of adding a GROUP BY that would
        // change the result cardinality.
        if (!empty($expressionNonAggregateColumns)) {
            $wrappedItems = [];
            foreach ($columns as $col) {
                $trimmed = trim($col);
                if (in_array($col, $expressionNonAggregateColumns, true)) {
                    $alias = null;
                    $base = $trimmed;
                    if (preg_match('/^(.*?)\s+AS\s+([a-zA-Z0-9_`"\']+)\s*$/is', $trimmed, $am)) {
                        $base = trim($am[1]);
                        $alias = trim($am[2], '`"\'');
                    }
                    $wrapped = 'MAX(' . $base . ')';
                    if ($alias !== null) {
                        $wrapped .= ' AS "' . $alias . '"';
                    }
                    $wrappedItems[] = $wrapped;
                } else {
                    $wrappedItems[] = $col;
                }
            }
            $newSelectList = $leadingSelect . implode(', ', array_map('trim', $wrappedItems)) . $trailingSelect;
            $sql = substr_replace($sql, $newSelectList, $selectStart + 6, $fromPos - $selectStart - 6);
        }

        if (empty($plainNonAggregateColumns)) {
            return $sql;
        }

        // Group by plain non-aggregate columns, without aliases (legacy WordPress
        // compatibility for SELECT COUNT(...), username FROM users).
        $groupColumns = [];
        foreach ($plainNonAggregateColumns as $col) {
            $expr = preg_replace('/\s+AS\s+[a-zA-Z0-9_`"]+\s*$/i', '', $col);
            $expr = preg_replace('/\s+[a-zA-Z0-9_`"]+\s*$/', '', $expr);
            $groupColumns[] = trim($expr);
        }
        if (empty($groupColumns)) {
            return $sql;
        }

        $insertBefore = null;
        foreach (['HAVING', 'ORDER BY', 'LIMIT', 'PROCEDURE', 'INTO', 'FOR', 'LOCK'] as $word) {
            $pos = $this->findTopLevelKeyword($sql, $word);
            if ($pos !== false && ($insertBefore === null || $pos < $insertBefore)) {
                $insertBefore = $pos;
            }
        }
        $groupSql = self::GROUP_BY_PREFIX . implode(', ', $groupColumns);
        if ($insertBefore === null) {
            return rtrim($sql) . ' ' . $groupSql;
        }
        return rtrim(substr($sql, 0, $insertBefore)) . ' ' . $groupSql . ' ' . ltrim(substr($sql, $insertBefore));
    }

    protected function convertToPostgresLimitSyntax($sql)
    {
        return preg_replace_callback('/\bLIMIT\s+(\d+)\s*,\s*(\d+)/i', function ($matches) {
            return 'LIMIT ' . $matches[2] . ' OFFSET ' . $matches[1];
        }, $sql);
    }

    private function findTopLevelKeyword(string $sql, string $keyword): int|false
    {
        $needle = strtoupper($keyword);
        $len = strlen($sql);
        $quote = null;
        $depth = 0;

        for ($i = 0; $i < $len; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                if ($char === $quote) {
                    if ($quote === "'" && $i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    if ($i > 0 && $sql[$i - 1] === '\\') {
                        continue;
                    }
                    $quote = null;
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
                continue;
            }
            if ($char === ')') {
                $depth--;
                continue;
            }
            if ($depth === 0 && strtoupper(substr($sql, $i, strlen($needle))) === $needle) {
                $before = $i > 0 ? $sql[$i - 1] : ' ';
                $after = $i + strlen($needle) < $len ? $sql[$i + strlen($needle)] : ' ';
                if (!preg_match('/[A-Za-z0-9_]/', $before) && !preg_match('/[A-Za-z0-9_]/', $after)) {
                    return $i;
                }
            }
        }

        return false;
    }

    protected function postgresTableSizeRewrite($schema = 'public')
    {
        return <<<SQL
        SELECT
            C.relname AS "table",
            S.n_live_tup AS "rows",
            pg_total_relation_size(C.oid) AS "bytes"
        FROM pg_class C
        LEFT JOIN pg_namespace N ON (N.oid = C.relnamespace)
        INNER JOIN pg_stat_user_tables S ON (S.relid = C.oid)
        WHERE N.nspname = '$schema' AND
            C.relname IN ('wp_comments','wp_options','wp_posts','wp_terms','wp_users')
        GROUP BY C.relname, pg_total_relation_size(C.oid), S.n_live_tup
        SQL;
    }
}
