<?php

/**
 * Translation helpers for MySQL-only scalar, date, string and JSON functions.
 */
class SQLRewriteFunctions
{
    private const CAST_PREFIX = 'CAST(';

    /**
     * Rewrite MySQL-only scalar functions used by WordPress and WooCommerce.
     */
    public static function rewriteScalarFunctions(string $sql): string
    {
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'IF', static function (array $args): ?string {
            if (count($args) !== 3) {
                return null;
            }
            return '(CASE WHEN ' . trim($args[0]) . ' THEN ' . trim($args[1]) . ' ELSE ' . trim($args[2]) . ' END)';
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'IFNULL', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return 'COALESCE(' . trim($args[0]) . ', ' . trim($args[1]) . ')';
        });

        // LAST_INSERT_ID() -> lastval(). pg4wp also tracks insert IDs in the driver.
        $sql = preg_replace('/\bLAST_INSERT_ID\s*\(\s*\)/i', 'lastval()', $sql);
        $sql = self::rewriteDateFunctions($sql);

        return self::rewriteStringAndJsonFunctions($sql);
    }

    private static function rewriteDateFunctions(string $sql): string
    {
        $sql = self::rewriteDatePartFunctions($sql);
        $sql = self::rewriteNamedDateFunctions($sql);

        return self::rewriteDateFormatFunctions($sql);
    }

    private static function rewriteDatePartFunctions(string $sql): string
    {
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
            $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, $mysqlFunc, static function (array $args) use ($pgPart): ?string {
                if (count($args) !== 1) {
                    return null;
                }
                return 'EXTRACT(' . $pgPart . ' FROM ' . trim($args[0]) . ')';
            });
        }

        return $sql;
    }

    private static function rewriteNamedDateFunctions(string $sql): string
    {
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'DAYOFWEEK', static function (array $args): ?string {
            if (count($args) !== 1) {
                return null;
            }
            return '(EXTRACT(DOW FROM ' . trim($args[0]) . ')::integer + 1)';
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'MONTHNAME', static function (array $args): ?string {
            if (count($args) !== 1) {
                return null;
            }
            return "trim(to_char(" . trim($args[0]) . ", 'Month'))";
        });

        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'DATE', static function (array $args): ?string {
            if (count($args) !== 1) {
                return null;
            }
            return self::CAST_PREFIX . trim($args[0]) . ' AS date)';
        });
    }

    private static function rewriteDateFormatFunctions(string $sql): string
    {
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'DATE_FORMAT', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return 'to_char(' . trim($args[0]) . ', ' . self::normalizeDateFormatArg(trim($args[1])) . ')';
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'FROM_UNIXTIME', static function (array $args): ?string {
            if (count($args) === 1) {
                return 'to_timestamp(' . trim($args[0]) . ')';
            }
            if (count($args) === 2) {
                return 'to_char(to_timestamp(' . trim($args[0]) . '), ' . self::normalizeDateFormatArg(trim($args[1])) . ')';
            }
            return null;
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'UNIX_TIMESTAMP', static function (string $raw, array $args): ?string {
            if (trim($raw) === '') {
                return self::CAST_PREFIX . 'ROUND(EXTRACT(EPOCH FROM CURRENT_TIMESTAMP)) AS BIGINT)';
            }
            if (count($args) === 1) {
                return self::CAST_PREFIX . 'ROUND(EXTRACT(EPOCH FROM ' . trim($args[0]) . ')) AS BIGINT)';
            }
            return null;
        });

        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'DATEDIFF', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return '((' . trim($args[0]) . ')::date - (' . trim($args[1]) . ')::date)';
        });
    }

    private static function rewriteStringAndJsonFunctions(string $sql): string
    {
        $sql = self::rewriteStringFunctions($sql);

        return self::rewriteJsonFunctions($sql);
    }

    private static function rewriteStringFunctions(string $sql): string
    {
        // FIELD(value, a, b, c) -> CASE value WHEN a THEN 1 ...
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'FIELD', static function (array $args): ?string {
            if (count($args) < 2) {
                return null;
            }
            $value = trim(array_shift($args));
            $case = 'CASE ' . $value;
            foreach ($args as $index => $arg) {
                $case .= ' WHEN ' . trim($arg) . ' THEN ' . ($index + 1);
            }
            return $case . ' ELSE 0 END';
        });

        // FIND_IN_SET(value, comma_list)
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'FIND_IN_SET', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return '(' . trim($args[0]) . ' = ANY(string_to_array(' . trim($args[1]) . ', \',\')))';
        });

        // LOCATE(substr, str[, pos]) and INSTR(str, substr).
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'LOCATE', static function (array $args): ?string {
            if (count($args) === 2) {
                return 'strpos(' . trim($args[1]) . ', ' . trim($args[0]) . ')';
            }
            if (count($args) === 3) {
                return '(strpos(substr(' . trim($args[1]) . ', ' . trim($args[2]) . '), ' . trim($args[0]) . ') + NULLIF(' . trim($args[2]) . ' - 1, 0))';
            }
            return null;
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'INSTR', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return 'strpos(' . trim($args[0]) . ', ' . trim($args[1]) . ')';
        });

        // GROUP_CONCAT([DISTINCT] expr [ORDER BY ...] [SEPARATOR sep]).
        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'GROUP_CONCAT', static function (string $raw): string {
            return self::rewriteGroupConcatArgs($raw);
        });
    }

    private static function rewriteJsonFunctions(string $sql): string
    {
        // JSON_UNQUOTE(JSON_EXTRACT(doc, '$.path')) and JSON_EXTRACT.
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'JSON_UNQUOTE', static function (array $args): ?string {
            if (count($args) !== 1) {
                return null;
            }
            return '(' . trim($args[0]) . ' #>> \'{}\')';
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'JSON_EXTRACT', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return 'jsonb_path_query_first((' . trim($args[0]) . ')::jsonb, ' . trim($args[1]) . '::jsonpath)';
        });

        // RAND([seed]) -> RANDOM().
        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'RAND', static function (): string {
            return 'RANDOM()';
        });
    }

    private static function rewriteGroupConcatArgs(string $raw): string
    {
        $inner = trim($raw);
        $separator = "','";
        if (preg_match('/\s+SEPARATOR\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")$/i', $inner, $match)) {
            $separator = $match[1];
            $inner = trim(substr($inner, 0, -strlen($match[0])));
        }

        $orderBody = '';
        if (preg_match('/^(.*?)\s+ORDER\s+BY\s+(.+)$/is', $inner, $match)) {
            $inner = trim($match[1]);
            $orderBody = trim($match[2]);
        }

        $distinct = '';
        if (preg_match('/^DISTINCT\s+(.+)$/is', $inner, $match)) {
            $distinct = 'DISTINCT ';
            $inner = trim($match[1]);
        }

        $castInner = self::CAST_PREFIX . $inner . ' AS TEXT)';
        $order = '';
        if ($orderBody !== '') {
            if ($distinct !== '') {
                // PostgreSQL requires ORDER BY expressions in a DISTINCT
                // aggregate to match the aggregate argument list.
                $direction = preg_match('/\b(ASC|DESC)\s*$/i', $orderBody, $match) ? ' ' . strtoupper($match[1]) : '';
                $order = ' ORDER BY ' . $castInner . $direction;
            } else {
                $order = ' ORDER BY ' . $orderBody;
            }
        }

        return 'string_agg(' . $distinct . $castInner . ', ' . $separator . $order . ')';
    }

    private static function normalizeDateFormatArg(string $format): string
    {
        if (preg_match("/^'((?:[^']|'')*)'$/", $format, $match)) {
            return "'" . str_replace("'", "''", self::mysqlDateFormatToPostgres(str_replace("''", "'", $match[1]))) . "'";
        }
        return $format;
    }

    /**
     * Rewrite a MySQL format string to a PostgreSQL to_char() format.
     */
    public static function mysqlDateFormatToPostgres(string $format): string
    {
        $map = [
            '%Y' => 'YYYY',
            '%y' => 'YY',
            '%m' => 'MM',
            '%c' => 'FMMM',
            '%d' => 'DD',
            '%e' => 'FMDD',
            '%H' => 'HH24',
            '%k' => 'FMHH24',
            '%h' => 'HH12',
            '%I' => 'HH12',
            '%i' => 'MI',
            '%s' => 'SS',
            '%S' => 'SS',
            '%f' => 'US',
            '%p' => 'AM',
            '%W' => 'FMDay',
            '%a' => 'Dy',
            '%M' => 'FMMonth',
            '%b' => 'Mon',
            '%T' => 'HH24:MI:SS',
            '%r' => 'HH12:MI:SS AM',
        ];

        $format = strtr($format, $map);

        // Remaining MySQL %x specifiers have no direct PostgreSQL equivalent.
        return preg_replace('/%[A-Za-z]/', '', $format);
    }
}
