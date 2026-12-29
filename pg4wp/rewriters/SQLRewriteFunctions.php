<?php

/**
 * Translation helpers for MySQL-only scalar, date, string, aggregate and JSON functions.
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
            $condition = trim($args[0]);
            return '(CASE WHEN CAST((' . $condition . ') AS BOOLEAN) THEN ' . trim($args[1])
                . ' ELSE ' . trim($args[2]) . ' END)';
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'IFNULL', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return 'COALESCE(' . trim($args[0]) . ', ' . trim($args[1]) . ')';
        });

        $sql = self::rewriteLastInsertId($sql);
        $sql = self::rewriteDateFunctions($sql);
        $sql = self::rewriteStringAndJsonFunctions($sql);
        $sql = self::rewriteNumericAggregates($sql);

        return self::rewriteCaseConditions($sql);
    }

    private static function isEmptyArgs(array $args): bool
    {
        return empty($args) || (count($args) === 1 && trim($args[0]) === '');
    }

    private static function rewriteLastInsertId(string $sql): string
    {
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'LAST_INSERT_ID', static function (array $args): ?string {
            if (self::isEmptyArgs($args)) {
                return 'lastval()';
            }
            if (count($args) === 1) {
                return trim($args[0]);
            }
            return null;
        });

        return $sql;
    }

    private static function rewriteDateFunctions(string $sql): string
    {
        $sql = self::rewriteDatePartFunctions($sql);
        $sql = self::rewriteNamedDateFunctions($sql);
        $sql = self::rewriteDateArithmetic($sql);
        $sql = self::rewriteDateFormatFunctions($sql);

        return self::rewriteClockFunctions($sql);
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

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'DAYNAME', static function (array $args): ?string {
            if (count($args) !== 1) {
                return null;
            }
            return "trim(to_char(" . trim($args[0]) . ", 'Day'))";
        });

        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'DATE', static function (array $args): ?string {
            if (count($args) !== 1) {
                return null;
            }
            return self::CAST_PREFIX . trim($args[0]) . ' AS date)';
        });
    }

    private static function rewriteDateArithmetic(string $sql): string
    {
        $sql = self::rewriteDateAddSubtract($sql, 'DATE_ADD', '+', false);
        $sql = self::rewriteDateAddSubtract($sql, 'DATE_SUB', '-', false);
        $sql = self::rewriteDateAddSubtract($sql, 'ADDDATE', '+', true);
        $sql = self::rewriteDateAddSubtract($sql, 'SUBDATE', '-', true);
        return self::rewriteTimestampDiff($sql);
    }

    private static function rewriteDateAddSubtract(string $sql, string $function, string $operator, bool $allowDays): string
    {
        return SQLRewriteUtils::rewriteFunctionCalls($sql, $function, static function (array $args) use ($operator, $allowDays): ?string {
            if (count($args) !== 2) {
                return null;
            }
            $date = trim($args[0]);
            $interval = self::parseIntervalArgument(trim($args[1]), $allowDays);
            if ($interval === null) {
                return null;
            }
            return '((' . $date . ') ' . $operator . ' ' . $interval . ')';
        });
    }

    private static function parseIntervalArgument(string $argument, bool $allowDays): ?string
    {
        if (preg_match(
            '/^INTERVAL\s+(.+?)\s+(YEAR|QUARTER|MONTH|WEEK|DAY|HOUR|MINUTE|SECOND|MICROSECOND)S?\s*$/i',
            $argument,
            $m
        )) {
            $quantity = trim($m[1]);
            $unit = strtolower($m[2]);
            $multiplier = match ($unit) {
                'quarter' => "3 months",
                'week' => '7 days',
                default => '1 ' . $unit,
            };
            return '((' . $quantity . ') * INTERVAL \'' . $multiplier . '\')';
        }
        if ($allowDays && preg_match('/^[+-]?[\d.]+$/', $argument) === 1) {
            return '((' . $argument . ') * INTERVAL \'1 day\')';
        }
        return null;
    }

    private static function rewriteTimestampDiff(string $sql): string
    {
        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'TIMESTAMPDIFF', static function (array $args): ?string {
            if (count($args) !== 3) {
                return null;
            }
            $unit = strtoupper(trim($args[0], " \t\n\r'\""));
            $unitMap = [
                'MICROSECOND' => 'microseconds',
                'SECOND' => 'seconds',
                'MINUTE' => 'minutes',
                'HOUR' => 'hours',
                'DAY' => 'days',
                'WEEK' => 'weeks',
                'MONTH' => 'months',
                'QUARTER' => 'months',
                'YEAR' => 'years',
            ];
            if (!isset($unitMap[$unit])) {
                return null;
            }
            $divisor = $unit === 'QUARTER' ? ' / 3' : '';
            return 'CAST(EXTRACT(EPOCH FROM ((' . trim($args[2]) . ')::timestamp - (' . trim($args[1])
                . ')::timestamp)) / EXTRACT(EPOCH FROM INTERVAL \'1 ' . $unitMap[$unit] . '\') AS BIGINT)' . $divisor;
        });
    }

    private static function rewriteClockFunctions(string $sql): string
    {
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'NOW', static function (array $args): ?string {
            if (self::isEmptyArgs($args)) {
                return 'CURRENT_TIMESTAMP';
            }
            if (count($args) === 1 && preg_match('/^\d+$/', trim($args[0])) === 1) {
                return 'CURRENT_TIMESTAMP(' . trim($args[0]) . ')';
            }
            return null;
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'CURDATE', static function (array $args): ?string {
            return self::isEmptyArgs($args) ? 'CURRENT_DATE' : null;
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'CURTIME', static function (array $args): ?string {
            return self::isEmptyArgs($args) ? 'CURRENT_TIME' : null;
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'SYSDATE', static function (array $args): ?string {
            return self::isEmptyArgs($args) ? 'CURRENT_TIMESTAMP' : null;
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'UTC_TIMESTAMP', static function (array $args): ?string {
            if (self::isEmptyArgs($args)) {
                return "CURRENT_TIMESTAMP AT TIME ZONE 'UTC'";
            }
            if (count($args) === 1 && preg_match('/^\d+$/', trim($args[0])) === 1) {
                return "CURRENT_TIMESTAMP(" . trim($args[0]) . ") AT TIME ZONE 'UTC'";
            }
            return null;
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'UTC_DATE', static function (array $args): ?string {
            return self::isEmptyArgs($args) ? "(CURRENT_TIMESTAMP AT TIME ZONE 'UTC')::date" : null;
        });

        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'UTC_TIME', static function (array $args): ?string {
            return self::isEmptyArgs($args) ? "(CURRENT_TIMESTAMP AT TIME ZONE 'UTC')::time" : null;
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
                return self::CAST_PREFIX . 'ROUND(EXTRACT(EPOCH FROM CAST(' . trim($args[0]) . ' AS TIMESTAMP))) AS BIGINT)';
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
        $sql = self::rewriteFieldFunction($sql);
        $sql = self::rewriteFindInSet($sql);
        $sql = self::rewriteLocateFunctions($sql);
        $sql = self::rewriteGroupConcat($sql);
        return self::rewriteConcatFunctions($sql);
    }

    private static function rewriteFieldFunction(string $sql): string
    {
        // FIELD(value, a, b, c) -> CASE value WHEN a THEN 1 ...
        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'FIELD', static function (array $args): ?string {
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
    }

    private static function rewriteFindInSet(string $sql): string
    {
        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'FIND_IN_SET', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            $needle = trim($args[0]);
            $haystack = trim($args[1]);
            return 'COALESCE(array_position(string_to_array((' . $haystack . ')::text, \',\'), (' . $needle . ')::text), 0)';
        });
    }

    private static function rewriteLocateFunctions(string $sql): string
    {
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'LOCATE', static function (array $args): ?string {
            if (count($args) === 2) {
                return 'strpos((' . trim($args[1]) . ')::text, (' . trim($args[0]) . ')::text)';
            }
            if (count($args) === 3) {
                $needle = trim($args[0]);
                $haystack = trim($args[1]);
                $start = trim($args[2]);
                return '(CASE WHEN strpos(substr((' . $haystack . ')::text, (' . $start . ')::int), (' . $needle
                    . ')::text) = 0 THEN 0 ELSE strpos(substr((' . $haystack . ')::text, (' . $start . ')::int), ('
                    . $needle . ')::text) + (' . $start . ')::int - 1 END)';
            }
            return null;
        });

        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'INSTR', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return 'strpos((' . trim($args[0]) . ')::text, (' . trim($args[1]) . ')::text)';
        });
    }

    private static function rewriteGroupConcat(string $sql): string
    {
        // GROUP_CONCAT([DISTINCT] expr [ORDER BY ...] [SEPARATOR sep]).
        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'GROUP_CONCAT', static function (string $raw): string {
            return self::rewriteGroupConcatArgs($raw);
        });
    }

    private static function rewriteConcatFunctions(string $sql): string
    {
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'CONCAT_WS', static function (array $args): ?string {
            if (count($args) < 2) {
                return null;
            }
            $castArgs = array_map(
                static fn (string $arg): string => 'CAST((' . trim($arg) . ') AS TEXT)',
                $args
            );
            return 'concat_ws(' . implode(', ', $castArgs) . ')';
        });

        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'CONCAT', static function (array $args): ?string {
            if (empty($args)) {
                return "''";
            }
            $nullChecks = [];
            foreach ($args as $arg) {
                $nullChecks[] = '(' . trim($arg) . ') IS NULL';
            }
            return '(CASE WHEN ' . implode(' OR ', $nullChecks) . ' THEN NULL ELSE concat('
                . implode(', ', array_map('trim', $args)) . ') END)';
        });
    }

    private static function rewriteJsonFunctions(string $sql): string
    {
        // JSON_UNQUOTE(JSON_EXTRACT(doc, '$.path')) and JSON_EXTRACT.
        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'JSON_UNQUOTE', static function (array $args): ?string {
            if (count($args) !== 1) {
                return null;
            }
            return 'trim(both \'"\' from (' . trim($args[0]) . ')::text)';
        });

        $sql = SQLRewriteUtils::rewriteFunctionCalls($sql, 'JSON_EXTRACT', static function (array $args): ?string {
            if (count($args) !== 2) {
                return null;
            }
            return 'jsonb_path_query_first((' . trim($args[0]) . ')::jsonb, ' . trim($args[1]) . '::jsonpath)';
        });

        // RAND([seed]) -> RANDOM().
        return SQLRewriteUtils::rewriteFunctionCalls($sql, 'RAND', static function (array $args): ?string {
            return count($args) <= 1 ? 'RANDOM()' : null;
        });
    }

    /**
     * MySQL treats numeric CASE WHEN conditions as booleans.
     */
    public static function rewriteCaseConditions(string $sql): string
    {
        return self::rewriteCaseSpans($sql);
    }

    private static function rewriteCaseSpans(string $sql): string
    {
        $length = strlen($sql);
        $out = '';
        $i = 0;
        while ($i < $length) {
            $char = $sql[$i];
            if ($char === "'" || $char === '"' || $char === '`') {
                $end = self::scanQuotedSpan($sql, $i);
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }
            if ($char === '-' && substr($sql, $i, 2) === '--') {
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $length : $end;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }
            if ($char === '/' && substr($sql, $i, 2) === '/*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }
            if (self::isWordAt($sql, $i, 'CASE')) {
                $end = self::findMatchingEnd($sql, $i + 4);
                if ($end !== null) {
                    $inner = substr($sql, $i + 4, $end - ($i + 4));
                    $inner = self::rewriteCaseSpans($inner);
                    if (preg_match('/^\s*WHEN\b/i', $inner) === 1) {
                        $inner = self::wrapWhenConditions($inner);
                    }
                    $out .= 'CASE' . $inner . 'END';
                    $i = $end + 3;
                    continue;
                }
            }
            $out .= $char;
            $i++;
        }
        return $out;
    }

    private static function wrapWhenConditions(string $inner): string
    {
        $length = strlen($inner);
        $tokens = [];
        $i = 0;
        $parenDepth = 0;
        while ($i < $length) {
            $char = $inner[$i];
            if ($char === "'" || $char === '"' || $char === '`') {
                $i = self::scanQuotedSpan($inner, $i);
                continue;
            }
            if ($char === '(') {
                $parenDepth++;
                $i++;
                continue;
            }
            if ($char === ')') {
                $parenDepth = max(0, $parenDepth - 1);
                $i++;
                continue;
            }
            if ($parenDepth === 0 && self::isWordAt($inner, $i, 'CASE')) {
                $end = self::findMatchingEnd($inner, $i + 4);
                if ($end !== null) {
                    $i = $end + 3;
                    continue;
                }
            }
            if ($parenDepth === 0) {
                foreach (['WHEN', 'THEN'] as $word) {
                    if (self::isWordAt($inner, $i, $word)) {
                        $tokens[] = ['type' => $word, 'start' => $i, 'end' => $i + strlen($word)];
                        $i += strlen($word);
                        continue 2;
                    }
                }
            }
            $i++;
        }
        $pairs = [];
        $pendingWhenEnd = null;
        foreach ($tokens as $token) {
            if ($token['type'] === 'WHEN') {
                $pendingWhenEnd = $token['end'];
            } elseif ($token['type'] === 'THEN' && $pendingWhenEnd !== null) {
                $pairs[] = [$pendingWhenEnd, $token['start']];
                $pendingWhenEnd = null;
            }
        }
        $out = '';
        $cursor = 0;
        foreach ($pairs as [$start, $end]) {
            $out .= substr($inner, $cursor, $start - $cursor);
            $condition = trim(substr($inner, $start, $end - $start));
            $out .= ' CAST((' . $condition . ') AS BOOLEAN) ';
            $cursor = $end;
        }
        return $out . substr($inner, $cursor);
    }

    private static function scanQuotedSpan(string $sql, int $start): int
    {
        $quote = $sql[$start];
        $length = strlen($sql);
        $i = $start + 1;
        while ($i < $length) {
            if ($sql[$i] === '\\' && $quote !== '`') {
                $i += 2;
                continue;
            }
            if ($sql[$i] === $quote) {
                if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                    $i += 2;
                    continue;
                }
                return $i + 1;
            }
            $i++;
        }
        return $length;
    }

    private static function isWordAt(string $sql, int $position, string $word): bool
    {
        $length = strlen($word);
        if (strncasecmp(substr($sql, $position, $length), $word, $length) !== 0) {
            return false;
        }
        $before = $position > 0 ? $sql[$position - 1] : ' ';
        $after = $position + $length < strlen($sql) ? $sql[$position + $length] : ' ';
        return preg_match('/\w/', $before) !== 1 && preg_match('/\w/', $after) !== 1;
    }

    private static function findMatchingEnd(string $sql, int $start): ?int
    {
        $length = strlen($sql);
        $depth = 1;
        $i = $start;
        while ($i < $length) {
            $char = $sql[$i];
            if ($char === "'" || $char === '"' || $char === '`') {
                $i = self::scanQuotedSpan($sql, $i);
                continue;
            }
            if ($char === '-' && substr($sql, $i, 2) === '--') {
                $next = strpos($sql, "\n", $i);
                $i = $next === false ? $length : $next;
                continue;
            }
            if ($char === '/' && substr($sql, $i, 2) === '/*') {
                $next = strpos($sql, '*/', $i + 2);
                $i = $next === false ? $length : $next + 2;
                continue;
            }
            if (self::isWordAt($sql, $i, 'CASE')) {
                $depth++;
                $i += 4;
                continue;
            }
            if (self::isWordAt($sql, $i, 'END')) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
                $i += 3;
                continue;
            }
            $i++;
        }
        return null;
    }

    /**
     * MySQL SUM/AVG implicitly convert text arguments to numbers. PostgreSQL
     * needs an explicit numeric cast; non-numeric strings count as zero.
     */
    public static function rewriteNumericAggregates(string $sql): string
    {
        $previous = null;
        $passes = 0;
        while ($sql !== $previous && $passes < 3) {
            $previous = $sql;
            $sql = self::rewriteOneNumericAggregate($sql, 'SUM');
            $sql = self::rewriteOneNumericAggregate($sql, 'AVG');
            $passes++;
        }
        return $sql;
    }

    private static function rewriteOneNumericAggregate(string $sql, string $function): string
    {
        return SQLRewriteUtils::rewriteFunctionCalls($sql, $function, static function (array $args) use ($function): ?string {
            if (count($args) !== 1) {
                return null;
            }
            $argument = trim($args[0]);
            $distinct = '';
            if (preg_match('/^DISTINCT\s+(.+)$/is', $argument, $m)) {
                $distinct = 'DISTINCT ';
                $argument = trim($m[1]);
            }
            if ($argument === '' || $argument === '*' || strpos($argument, '::numeric ELSE 0 END') !== false) {
                return null;
            }
            return strtoupper($function) . '(' . $distinct . self::numericCoercionExpression($argument) . ')';
        });
    }

    private static function numericCoercionExpression(string $expression): string
    {
        $pattern = "'^[+-]?([0-9]+([.][0-9]*)?|[.][0-9]+)([eE][+-]?[0-9]+)?$'";
        return '(CASE WHEN (' . $expression . ') IS NULL THEN NULL WHEN TRIM((' . $expression . ')::text) ~ '
            . $pattern . ' THEN TRIM((' . $expression . ')::text)::numeric ELSE 0 END)';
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
            $decoded = str_replace("''", "'", $match[1]);
            return "'" . str_replace("'", "''", self::mysqlDateFormatToPostgres($decoded)) . "'";
        }
        return $format;
    }

    /**
     * Rewrite a MySQL format string to a PostgreSQL to_char() format.
     */
    public static function mysqlDateFormatToPostgres(string $format): string
    {
        $format = str_replace('%%', "\x01", $format);
        $map = [
            '%Y' => 'YYYY',
            '%y' => 'YY',
            '%m' => 'MM',
            '%c' => 'FMMM',
            '%d' => 'DD',
            '%e' => 'FMDD',
            '%D' => 'FMDDth',
            '%H' => 'HH24',
            '%k' => 'FMHH24',
            '%h' => 'HH12',
            '%I' => 'HH12',
            '%l' => 'FMHH12',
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
            '%j' => 'DDD',
            '%w' => 'D',
            '%U' => 'WW',
            '%u' => 'IW',
            '%V' => 'WW',
            '%v' => 'IW',
            '%X' => 'IYYY',
            '%x' => 'IYYY',
        ];

        $format = strtr($format, $map);
        $format = preg_replace('/%[A-Za-z]/', '', $format);
        return str_replace("\x01", '%', $format);
    }
}
