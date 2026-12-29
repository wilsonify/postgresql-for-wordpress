<?php

if (!defined('PG4WP_NUL_SENTINEL')) {
    define('PG4WP_NUL_SENTINEL', '__PG4WP_NUL_BYTE_7C3E__');
}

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

/**
 * Encode a NUL byte for storage in a PostgreSQL text value.
 */
function pg4wpEncodeNul($value)
{
    return is_string($value) ? str_replace("\0", PG4WP_NUL_SENTINEL, $value) : $value;
}

/**
 * Restore NUL bytes encoded by pg4wpEncodeNul().
 */
function pg4wpDecodeNul($value)
{
    return is_string($value) ? str_replace(PG4WP_NUL_SENTINEL, "\0", $value) : $value;
}

/**
 * Decode PostgreSQL's bytea text output into the raw bytes MySQL returns.
 */
function pg4wpDecodeByteaValue($value)
{
    if (!is_string($value)) {
        return $value;
    }
    if (strncmp($value, '\\x', 2) === 0) {
        $hex = substr($value, 2);
        if ($hex === '') {
            return '';
        }
        if (strlen($hex) % 2 === 0 && preg_match('/^[0-9a-fA-F]+$/', $hex) === 1) {
            $decoded = @hex2bin($hex);
            return $decoded === false ? $value : $decoded;
        }
        return $value;
    }
    return preg_replace_callback(
        '/\\\\(?:\\\\([\\s\\S])|([0-7]{3}))/',
        static function (array $matches): string {
            if (($matches[1] ?? '') !== '') {
                return $matches[1];
            }
            return chr((int) octdec($matches[2]));
        },
        $value
    );
}

/**
 * Normalize one fetched PostgreSQL value to the MySQL/mysqli representation.
 */
function pg4wpDecodeValueForPgType(string $type, $value)
{
    if ($value === null) {
        return null;
    }
    $normalizedType = strtolower($type);
    if (in_array($normalizedType, ['int2', 'int4', 'int8'], true)) {
        return is_numeric($value) ? (int) $value : $value;
    }
    if ($normalizedType === 'bool') {
        if ($value === 't' || $value === true) {
            return '1';
        }
        if ($value === 'f' || $value === false) {
            return '0';
        }
        return $value;
    }
    if ($normalizedType === 'bytea') {
        return pg4wpDecodeByteaValue((string) $value);
    }
    return pg4wpDecodeNul((string) $value);
}

/**
 * Escape a string using MySQL client escaping rules. The rewriters then
 * normalize those literals to PostgreSQL standard_conforming_strings syntax.
 */
function pg4wpEscapeMySqlString($string)
{
    return strtr((string) $string, [
        '\\' => '\\\\',
        "\0" => '\\0',
        "\n" => '\\n',
        "\r" => '\\r',
        "'" => "\\'",
        '"' => '\\"',
        "\x1a" => '\\Z',
    ]);
}

function createSQLRewriter(string $sql): AbstractSQLRewriter
{
    $sql = ltrim($sql);
    $multiWordPattern = '/^(REPLACE INTO|ALTER TABLE|CREATE TEMPORARY TABLE|CREATE TABLE|DROP TEMPORARY TABLE|DROP TABLE|SHOW FULL COLUMNS|SHOW COLUMNS|SHOW INDEX|SHOW KEYS|SHOW VARIABLES|SHOW STATUS|SHOW TABLES|SHOW TABLE STATUS|OPTIMIZE TABLE|START TRANSACTION|TRUNCATE TABLE|TRUNCATE)\b/i';
    $singleWordPattern = '/^(SELECT|INSERT|UPDATE|DELETE|DESCRIBE|DESC\b|EXPLAIN|SET|BEGIN|COMMIT|ROLLBACK)\b/i';
    if (preg_match($multiWordPattern, $sql, $matches) || preg_match($singleWordPattern, $sql, $matches)) {
        $type = str_replace(' ', '', ucwords(str_replace('_', ' ', strtolower($matches[1]))));
        $classMap = [
            'ShowKeys' => 'ShowIndex',
            'Desc' => 'Describe',
            'TruncateTable' => 'Truncate',
            'CreateTemporaryTable' => 'CreateTable',
            'DropTemporaryTable' => 'DropTable',
            'StartTransaction' => 'Transaction',
            'Begin' => 'Transaction',
            'Commit' => 'Transaction',
            'Rollback' => 'Transaction',
        ];
        $type = $classMap[$type] ?? $type;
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
    global $wpdb;

    $initial = $sql;
    $sql = SQLRewriteUtils::convertDoubleQuotedStringLiterals($sql);
    $rewriter = createSQLRewriter(trim($sql));
    $rewriterType = $rewriter->type();
    $sql = $rewriter->rewrite();
    $logto = strtoupper($rewriterType);

    if (in_array($rewriterType, ['CreateTable', 'AlterTable', 'DropTable', 'Truncate'], true)) {
        SQLRewriteSchema::resetCache();
    }

    $sql = correctMetaValue($sql);
    $sql = handleInterval($sql);
    $sql = cleanAndCapitalize($sql);
    $sql = correctEmptyInStatements($sql);
    $sql = SQLRewriteUtils::normalizeStringLiterals($sql);
    if (in_array($rewriterType, ['Select', 'Insert', 'Update', 'Delete', 'ReplaceInto', 'Explain'], true)) {
        $sql = SQLRewriteUtils::rewriteBinaryPrefixes($sql);
    }

    // PostgreSQL has no DUAL table.
    $sql = SQLRewriteUtils::transformCode($sql, static function (string $code): string {
        return preg_replace('/\s+FROM\s+DUAL\b/i', '', $code);
    });

    if ($logto === 'INSERT' || $logto === 'REPLACEINTO') {
        pg4wpCacheInsertId($sql);
    } elseif (isset($GLOBALS['pg4wp_queued_query'])) {
        pg_query($GLOBALS['pg4wp_queued_query']);
        unset($GLOBALS['pg4wp_queued_query']);
    }

    if (defined('WP_INSTALLING') && WP_INSTALLING && isset($wpdb->terms)
        && ($logto === 'INSERT' || $logto === 'REPLACEINTO')
        && stripos($sql, 'INSERT INTO ' . $wpdb->terms . ' ') !== false) {
        $sql .= ';SELECT setval(\'' . $wpdb->terms . '_term_id_seq\', (SELECT MAX(term_id) FROM ' . $wpdb->terms . ')+1);';
    }

    if (defined('PG4WP_DEBUG') && PG4WP_DEBUG) {
        if ($initial != $sql) {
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
    $pattern = '/INSERT INTO\s+"?([\w.]+)"?\s*(?:\(([^)]+)\))?/i';
    preg_match($pattern, $sql, $matches);

    if (isset($matches[1])) {
        $GLOBALS['pg4wp_ins_table'] = trim($matches[1], '"');
    }

    if (isset($matches[2])) {
        $columns = array_map(function ($column) {
            return trim(trim($column), '"` ');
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
    return SQLRewriteUtils::transformCode($sql, static function (string $code): string {
        $code = preg_replace(
            '/\b((?:\w+\.)?(?:meta_value|option_value))\s*=\s*(-?\d+(?:\.\d+)?)\b/i',
            "$1 = '$2'",
            $code
        );
        return preg_replace(
            '/\b((?:\w+\.)?meta_value)\s*<\s*(\d+)\b/i',
            'CAST($1 AS BIGINT) < $2',
            $code
        );
    });
}

/**
 * Handle interval expressions in SQL query.
 *
 * @param string $sql SQL query string
 * @return string Modified SQL query string
 */
function handleInterval($sql)
{
    return SQLRewriteUtils::transformCode($sql, static function (string $code): string {
        return preg_replace_callback(
            '/\bINTERVAL\s+(-?\d+(?:\.\d+)?)\s+(YEAR|QUARTER|MONTH|WEEK|DAY|HOUR|MINUTE|SECOND)S?\b/i',
            static function (array $m): string {
                $quantity = $m[1];
                $unit = strtoupper($m[2]);
                $interval = match ($unit) {
                    'QUARTER' => "3 months",
                    'WEEK' => '7 days',
                    default => '1 ' . strtolower($unit),
                };
                return '((' . $quantity . ') * INTERVAL \'' . $interval . '\')';
            },
            $code
        );
    });
}

/**
 * Clean SQL query from illegal characters and handle capitalization.
 *
 * @param string $sql SQL query string
 * @return string Modified SQL query string
 */
function cleanAndCapitalize($sql)
{
    $sql = SQLRewriteUtils::cleanBacktickIdentifiers($sql);
    if (false !== strpos($sql, 'ID')) {
        $sql = SQLRewriteUtils::quoteUppercaseIdIdentifiers($sql);
    }
    return $sql;
}

function quoteUppercaseIdIdentifiers(string $sql): string
{
    return SQLRewriteUtils::quoteUppercaseIdIdentifiers($sql);
}

/**
 * Correct empty IN statements in SQL query.
 *
 * @param string $sql SQL query string
 * @return string Modified SQL query string
 */
function correctEmptyInStatements($sql)
{
    $search = ["IN ('')", "IN ( '')", 'IN ()'];
    foreach ($search as $needle) {
        $sql = str_replace($needle, 'IN (NULL)', $sql);
    }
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
    return SQLRewriteUtils::normalizeStringLiterals($sql);
}
