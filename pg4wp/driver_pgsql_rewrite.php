<?php

const PG4WP_SET_CLAUSE = ' SET ';
const PG4WP_VALUES_CLAUSE = ' VALUES';

// Autoload function to automatically require rewriter classes from the "rewriters" folder
// and the dedicated exceptions from the "exceptions" folder
spl_autoload_register(function ($className) {
    foreach (['rewriters', 'exceptions'] as $directory) {
        $filePath = PG4WP_ROOT . '/' . $directory . '/' . $className . '.php';
        if (file_exists($filePath)) {
            require_once $filePath;
            return;
        }
    }
});


function createSQLRewriter(string $sql): AbstractSQLRewriter
{
    $sql = ltrim($sql);
    // Keep the longer SHOW forms before SHOW TABLES / SHOW COLUMNS, and
    // DESCRIBE before DESC. Split the statement list into two regexes to keep
    // each expression simple.
    $multiWordPattern = '/^(REPLACE INTO|ALTER TABLE|CREATE TABLE|DROP TABLE|SHOW FULL COLUMNS|SHOW COLUMNS|SHOW INDEX|SHOW KEYS|SHOW VARIABLES|SHOW STATUS|SHOW TABLES|SHOW TABLE STATUS|OPTIMIZE TABLE|START TRANSACTION)\b/i';
    $singleWordPattern = '/^(SELECT|INSERT|UPDATE|DELETE|DESCRIBE|DESC\b|EXPLAIN|SET|BEGIN|COMMIT|ROLLBACK)\b/i';
    if (preg_match($multiWordPattern, $sql, $matches) || preg_match($singleWordPattern, $sql, $matches)) {
        // Convert to a format suitable for class names (e.g., "SHOW TABLES" becomes "ShowTables")
        $type = str_replace(' ', '', ucwords(str_replace('_', ' ', strtolower($matches[1]))));
        if ($type === 'ShowKeys') {
            $type = 'ShowIndex';
        }
        $className = $type . 'SQLRewriter';

        if (class_exists($className)) {
            return new $className($sql);
        }

        throw new PG4WPUnsupportedSqlException("No class defined to handle SQL type: " . $type);
    }

    throw new PG4WPUnsupportedSqlException("Invalid or unsupported SQL statement.");
}


function pg4wpRewrite($sql)
{
    // Note:  Can be called from constructor before $wpdb is set
    global $wpdb;

    $initial = $sql;
    // The end of the query may be protected against changes
    $end = '';

    $rewriter = createSQLRewriter(trim($sql));
    $sql = $rewriter->rewrite();
    $logto = strtoupper($rewriter->type());
    switch ($rewriter->type()) {
        case 'Update':
            // This will avoid modifications to anything following ' SET '
            if (false !== strpos($sql, PG4WP_SET_CLAUSE)) {
                list($sql, $end) = explode(PG4WP_SET_CLAUSE, $sql, 2);
                $end = PG4WP_SET_CLAUSE . $end;
            }
            break;
        case 'Insert':
            // This will avoid modifications to anything following ' VALUES'
            if (false !== strpos($sql, PG4WP_VALUES_CLAUSE)) {
                list($sql, $end) = explode(PG4WP_VALUES_CLAUSE, $sql, 2);
                $end = PG4WP_VALUES_CLAUSE . $end;
            }

            // When installing, the sequence for table terms has to be updated
            if(defined('WP_INSTALLING') && WP_INSTALLING && isset($wpdb) && false !== strpos($sql, 'INSERT INTO `' . $wpdb->terms . '`')) {
                $end .= ';SELECT setval(\'' . $wpdb->terms . '_term_id_seq\', (SELECT MAX(term_id) FROM ' . $wpdb->terms . ')+1);';
            }
            break;
        default:
    }

    $sql = correctMetaValue($sql);
    $sql = handleInterval($sql);
    $sql = cleanAndCapitalize($sql);
    $sql = correctEmptyInStatements($sql);
    $sql = correctQuoting($sql);

    // Put back the end of the query if it was separated
    $sql .= $end;

    // PostgreSQL has no DUAL table.
    $sql = preg_replace('/\s+FROM\s+DUAL\b/i', '', $sql);

    // For insert ID caching
    if($logto == 'INSERT') {
        pg4wpCacheInsertId($sql);
    } elseif(isset($GLOBALS['pg4wp_queued_query'])) {
        pg_query($GLOBALS['pg4wp_queued_query']);
        unset($GLOBALS['pg4wp_queued_query']);
    }

    if(PG4WP_DEBUG) {
        if($initial != $sql) {
            error_log('[' . microtime(true) . "] Converting :\n$initial\n---- to ----\n$sql\n---------------------\n", 3, PG4WP_LOG . 'pg4wp_' . $logto . '.log');
        } else {
            error_log('[' . microtime(true) . "] $sql\n---------------------\n", 3, PG4WP_LOG . 'pg4wp_unmodified.log');
        }
    }
    return $sql;
}

/**
 * Cache the table and first column of an INSERT statement for insert ID lookups.
 *
 * @param string $sql SQL query string
 */
function pg4wpCacheInsertId($sql)
{
    $pattern = '/INSERT INTO "?(\w+)"? \(([^)]+)\)/i';
    preg_match($pattern, $sql, $matches);

    if (isset($matches[1])) {
        $GLOBALS['pg4wp_ins_table'] = $matches[1];
    }

    if (isset($matches[2])) {
        $columns = array_map(function ($column) {
            return trim(trim($column), '"');
        }, explode(',', $matches[2]));
        if (isset($columns[0])) {
            $GLOBALS['pg4wp_ins_field'] = $columns[0];
        }
    }

    $GLOBALS['pg4wp_last_insert'] = $sql;
}

/**
 * Correct the meta_value field for WP 2.9.1 and add type cast.
 *
 * @param string $sql SQL query string
 * @return string Modified SQL query string
 */
function correctMetaValue($sql)
{
    // WP 2.9.1 uses a comparison where text data is not quoted
    $sql = preg_replace('/AND meta_value = (-?\d+)/', 'AND meta_value = \'$1\'', $sql);
    // Add type cast for meta_value field when it's compared to number
    $sql = preg_replace('/AND meta_value < (\d+)/', 'AND meta_value::bigint < $1', $sql);
    return $sql;
}

/**
 * Handle interval expressions in SQL query.
 *
 * @param string $sql SQL query string
 * @return string Modified SQL query string
 */
function handleInterval($sql)
{
    // Generic "INTERVAL xx YEAR|MONTH|DAY|HOUR|MINUTE|SECOND" handler.
    // MySQL units can be plural and there may be no space before the unit.
    $sql = preg_replace('/INTERVAL\s+(\d+)\s+(YEAR|MONTH|DAY|HOUR|MINUTE|SECOND|WEEK)S?\b/i', "'\$1 \$2'::interval", $sql);
    // DATE_ADD / DATE_SUB with interval syntax.
    $sql = preg_replace('/DATE_ADD\s*\(([^,]+),\s*INTERVAL\s+(\d+)\s+(YEAR|MONTH|DAY|HOUR|MINUTE|SECOND|WEEK)S?\s*\)/i', '($1 + \'$2 $3\'::interval)', $sql);
    $sql = preg_replace('/DATE_SUB\s*\(([^,]+),\s*INTERVAL\s+(\d+)\s+(YEAR|MONTH|DAY|HOUR|MINUTE|SECOND|WEEK)S?\s*\)/i', '($1 - \'$2 $3\'::interval)', $sql);
    // Legacy DATE_SUB(date, expr) handler used by older plugins.
    $sql = preg_replace('/DATE_SUB\s*\(([^,]+),([^\)]+)\)/i', '($1::timestamp - $2)', $sql);
    return $sql;
}

/**
 * Clean SQL query from illegal characters and handle capitalization.
 *
 * @param string $sql SQL query string
 * @return string Modified SQL query string
 */
function cleanAndCapitalize($sql)
{
    // MySQL backticks quote identifiers. Most WordPress identifiers are
    // lowercase, but reserved words (for example `order`, `key`, `default`)
    // must stay quoted in PostgreSQL.
    $reserved = [
        'all', 'analyse', 'analyze', 'and', 'any', 'array', 'as', 'asc', 'asymmetric',
        'both', 'case', 'cast', 'check', 'collate', 'column', 'constraint', 'create',
        'current_date', 'current_role', 'current_time', 'current_timestamp', 'current_user',
        'default', 'deferrable', 'desc', 'distinct', 'do', 'else', 'end', 'except', 'false',
        'fetch', 'for', 'foreign', 'from', 'grant', 'group', 'having', 'in', 'initially',
        'intersect', 'into', 'lateral', 'leading', 'limit', 'localtime', 'localtimestamp',
        'not', 'null', 'offset', 'on', 'only', 'or', 'order', 'placing', 'primary',
        'references', 'returning', 'select', 'session_user', 'some', 'symmetric', 'table',
        'then', 'to', 'trailing', 'true', 'union', 'unique', 'user', 'using', 'variadic',
        'when', 'where', 'window', 'with', 'key', 'index', 'values', 'value', 'date', 'time',
        'timestamp',
    ];
    $sql = preg_replace_callback('/`([^`]+)`/', function ($m) use ($reserved) {
        $name = $m[1];
        if (in_array(strtolower($name), $reserved, true)) {
            return '"' . $name . '"';
        }
        return $name;
    }, $sql);
    // Remove remaining backticks inside identifiers.
    $sql = str_replace('`', '', $sql);
    // WordPress uses uppercase ID columns (ID, comment_ID, post_ID, ...).
    // Quote them as identifiers without touching string literals or already
    // quoted identifiers.
    if (false !== strpos($sql, 'ID')) {
        $sql = quoteUppercaseIdIdentifiers($sql);
    }
    return $sql;
}

function quoteUppercaseIdIdentifiers(string $sql): string
{
    $result = '';
    $len = strlen($sql);
    $i = 0;

    while ($i < $len) {
        $char = $sql[$i];
        if ($char === "'" || $char === '"') {
            $end = findQuotedEnd($sql, $i, $char);
            $result .= substr($sql, $i, $end - $i + 1);
            $i = $end + 1;
            continue;
        }
        if (preg_match('/[A-Za-z_]/', $char)) {
            $end = $i;
            while ($end + 1 < $len && preg_match('/\w/', $sql[$end + 1])) {
                $end++;
            }
            $token = substr($sql, $i, $end - $i + 1);
            $result .= preg_match('/^(?:\w*_)?ID$/', $token) ? '"' . $token . '"' : $token;
            $i = $end + 1;
            continue;
        }
        $result .= $char;
        $i++;
    }

    return $result;
}

function findQuotedEnd(string $sql, int $start, string $quote): int
{
    $len = strlen($sql);
    $i = $start + 1;
    while ($i < $len) {
        if ($sql[$i] === $quote) {
            if ($quote === "'" && $i + 1 < $len && $sql[$i + 1] === "'") {
                $i += 2;
                continue;
            }
            if ($i > 0 && $sql[$i - 1] === '\\') {
                $i++;
                continue;
            }
            return $i;
        }
        $i++;
    }
    return $len - 1;
}

/**
 * Correct empty IN statements in SQL query.
 *
 * @param string $sql SQL query string
 * @return string Modified SQL query string
 */
function correctEmptyInStatements($sql)
{
    $search = ['IN (\'\')', 'IN ( \'\' )', 'IN ()'];
    $replace = 'IN (NULL)';
    $sql = str_replace($search, $replace, $sql);
    return $sql;
}

/**
 * Correct quoting for PostgreSQL 9.1+ compatibility.
 *
 * @param string $sql SQL query string
 * @return string Modified SQL query string
 */
function correctQuoting($sql)
{
    $sql = str_replace("\\'", "''", $sql);
    $sql = str_replace('\"', '"', $sql);
    return $sql;
}
