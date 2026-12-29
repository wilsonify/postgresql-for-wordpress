<?php

/**
 * Schema-aware helpers used by DML rewriters when a PostgreSQL connection is
 * available. They resolve real conflict targets (instead of guessing primary
 * keys) and convert literal values for bytea columns safely.
 */
class SQLRewriteSchema
{
    private const CACHE_GLOBAL = 'pg4wp_schema_cache';

    public static function resetCache(): void
    {
        unset($GLOBALS[self::CACHE_GLOBAL]);
    }

    private static function connection()
    {
        $connection = $GLOBALS['pg4wp_conn'] ?? null;
        if (!$connection || (!is_object($connection) && !is_resource($connection))) {
            return null;
        }
        return $connection;
    }

    /**
     * @return array<string,string> Lowercase column name => PostgreSQL type name.
     */
    public static function getColumns(string $table): array
    {
        $key = strtolower(trim($table, " \t\n\r`\""));
        if ($key === '') {
            return [];
        }
        if (isset($GLOBALS[self::CACHE_GLOBAL]['columns'][$key])) {
            return $GLOBALS[self::CACHE_GLOBAL]['columns'][$key];
        }
        $result = self::runQuery(
            'SELECT a.attname, t.typname
             FROM pg_attribute a
             JOIN pg_class c ON c.oid = a.attrelid
             JOIN pg_type t ON t.oid = a.atttypid
             WHERE c.oid = to_regclass($1) AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum',
            [trim($table, " \t\n\r`\"")]
        );
        $columns = [];
        if (is_array($result)) {
            foreach ($result as $row) {
                $columns[strtolower((string) $row[0])] = strtolower((string) $row[1]);
            }
        }
        $GLOBALS[self::CACHE_GLOBAL]['columns'][$key] = $columns;
        return $columns;
    }

    /**
     * @return array<int,array{primary:bool,columns:string[]}>
     */
    public static function getUniqueKeys(string $table): array
    {
        $rawTable = trim($table, " \t\n\r`\"");
        $key = strtolower($rawTable);
        if ($key === '') {
            return [];
        }
        if (isset($GLOBALS[self::CACHE_GLOBAL]['keys'][$key])) {
            return $GLOBALS[self::CACHE_GLOBAL]['keys'][$key];
        }
        $result = self::runQuery(
            'SELECT i.indexrelid::text, i.indisprimary, a.attname
             FROM pg_index i
             JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord) ON k.ord <= i.indnkeyatts
             JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum
             WHERE i.indrelid = to_regclass($1)
               AND i.indisvalid AND i.indisready AND i.indisunique
               AND i.indpred IS NULL
               AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY i.indisprimary DESC, i.indexrelid, k.ord',
            [$rawTable]
        );
        $grouped = [];
        if (is_array($result)) {
            foreach ($result as $row) {
                $indexId = (string) $row[0];
                if (!isset($grouped[$indexId])) {
                    $grouped[$indexId] = [
                        'primary' => ((string) $row[1]) === 't',
                        'columns' => [],
                    ];
                }
                $grouped[$indexId]['columns'][] = (string) $row[2];
            }
        }
        $keys = array_values($grouped);
        $GLOBALS[self::CACHE_GLOBAL]['keys'][$key] = $keys;
        return $keys;
    }

    /**
     * Pick a PostgreSQL ON CONFLICT target that matches the MySQL duplicate key
     * behaviour. Returns null when no unique key uses the inserted columns.
     *
     * @param string[] $insertColumns
     * @param string[] $fallbackColumns
     * @return string[]|null
     */
    public static function resolveConflictColumns(string $table, array $insertColumns, array $fallbackColumns = []): ?array
    {
        $insertColumns = self::normalizeColumnList($insertColumns);
        $keys = self::getUniqueKeys($table);
        if (!empty($keys)) {
            if (empty($insertColumns)) {
                return null;
            }
            foreach ($keys as $key) {
                $candidate = self::normalizeColumnList($key['columns']);
                if (!empty($candidate) && count(array_diff($candidate, $insertColumns)) === 0) {
                    return $key['columns'];
                }
            }
            return null;
        }

        $tableLower = strtolower($table);
        if (preg_match('/wc_admin_note_actions$/', $tableLower)) {
            return null;
        }
        $candidates = array_unique(array_merge($insertColumns, self::normalizeColumnList($fallbackColumns)));
        if (in_array('option_name', $candidates, true)) {
            return ['option_name'];
        }
        if (in_array('meta_name', $candidates, true)) {
            return ['meta_name'];
        }
        if (preg_match('/woocommerce_sessions/', $tableLower) && in_array('session_key', $candidates, true)) {
            return ['session_key'];
        }
        if (in_array('meta_key', $candidates, true) && preg_match('/sitemeta$/', $tableLower)) {
            return ['meta_key'];
        }
        if (preg_match('/wp_(?:term|post|comment)meta\b/', $tableLower) && in_array('meta_id', $candidates, true)) {
            return ['meta_id'];
        }
        if (preg_match('/wp_usermeta\b/', $tableLower) && in_array('umeta_id', $candidates, true)) {
            return ['umeta_id'];
        }
        $fallback = self::normalizeColumnList($fallbackColumns);
        if (!empty($fallback)) {
            return [$fallback[0]];
        }
        $insertNormalized = self::normalizeColumnList($insertColumns);
        return empty($insertNormalized) ? null : [$insertColumns[0]];
    }

    /**
     * Convert direct string literals for bytea columns in an INSERT VALUES list.
     *
     * @param string[] $columns
     */
    public static function convertByteaLiteralsInValues(string $table, array $columns, string $valuesSql): string
    {
        $types = self::getColumns($table);
        if (empty($types)) {
            return $valuesSql;
        }
        if (empty($columns)) {
            $columns = array_keys($types);
        }
        $byteaPositions = [];
        foreach (array_values($columns) as $index => $column) {
            $name = strtolower(trim((string) $column, " \t\n\r`\""));
            if (($types[$name] ?? '') === 'bytea') {
                $byteaPositions[$index] = true;
            }
        }
        if (empty($byteaPositions)) {
            return $valuesSql;
        }

        $valuesPos = SQLRewriteUtils::findTopLevelKeywordPosition($valuesSql, 'VALUES', 0);
        if ($valuesPos === null) {
            return $valuesSql;
        }
        $open = strpos($valuesSql, '(', $valuesPos);
        if ($open === false) {
            return $valuesSql;
        }
        $prefix = substr($valuesSql, 0, $open);
        $tail = substr($valuesSql, $open);
        $groups = SQLRewriteUtils::splitTopLevel($tail, ',');
        foreach ($groups as $groupIndex => $group) {
            $trimmed = trim($group);
            if ($trimmed === '' || $trimmed[0] !== '(') {
                return $valuesSql;
            }
            $close = SQLRewriteUtils::findMatchingParenPosition($trimmed, 0);
            if ($close === null || $close !== strlen($trimmed) - 1) {
                return $valuesSql;
            }
            $inner = substr($trimmed, 1, -1);
            $values = SQLRewriteUtils::splitTopLevel($inner, ',');
            $changed = false;
            foreach ($byteaPositions as $position => $_) {
                if (!array_key_exists($position, $values)) {
                    continue;
                }
                $converted = self::convertLiteralToBytea(trim($values[$position]));
                if ($converted !== null) {
                    $values[$position] = ' ' . $converted;
                    $changed = true;
                }
            }
            if ($changed) {
                $groups[$groupIndex] = '(' . trim(implode(',', $values)) . ')';
            }
        }
        return $prefix . implode(', ', $groups);
    }

    /**
     * Convert direct string literals for bytea columns in UPDATE SET assignments.
     */
    public static function convertByteaLiteralsInAssignments(string $table, string $assignments, ?string $alias = null): string
    {
        $types = self::getColumns($table);
        if (empty($types)) {
            return $assignments;
        }
        $byteaColumns = array_keys(array_filter($types, static fn (string $type): bool => $type === 'bytea'));
        if (empty($byteaColumns)) {
            return $assignments;
        }
        $parts = SQLRewriteUtils::splitTopLevel($assignments, ',');
        foreach ($parts as $index => $assignment) {
            $assignmentParts = SQLRewriteUtils::splitTopLevelKeyword($assignment, '=');
            if (count($assignmentParts) < 2) {
                continue;
            }
            $left = trim(array_shift($assignmentParts));
            if ($alias !== null && stripos($left, $alias . '.') === 0) {
                $left = substr($left, strlen($alias) + 1);
            }
            $column = strtolower(trim($left, " \t\n\r`\""));
            if (!in_array($column, $byteaColumns, true)) {
                continue;
            }
            $right = trim(implode('=', $assignmentParts));
            $converted = self::convertLiteralToBytea($right);
            if ($converted !== null) {
                $parts[$index] = ' ' . trim($left) . ' = ' . $converted;
            }
        }
        return implode(', ', $parts);
    }

    private static function convertLiteralToBytea(string $expression): ?string
    {
        $expr = trim($expression);
        if ($expr === '' || strcasecmp($expr, 'NULL') === 0) {
            return null;
        }
        if (preg_match('/^_binary\s+(.+)$/is', $expr, $m)) {
            $expr = trim($m[1]);
        }
        if (preg_match("/^'((?:[^'\\\\]|\\\\.|'')*)'$/s", $expr) === 1) {
            $parsed = SQLRewriteUtils::parseStringLiteralAt($expr, 0);
            if ($parsed !== null && $parsed[1] === strlen($expr)) {
                return "decode('" . bin2hex($parsed[0]) . "', 'hex')";
            }
        }
        if (preg_match('/^(?:0x([0-9A-Fa-f]+)|[xX]\'([0-9A-Fa-f]+)\')$/', $expr, $m)) {
            $hex = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
            return "decode('" . $hex . "', 'hex')";
        }
        return null;
    }

    /**
     * @param string[] $columns
     * @return string[]
     */
    private static function normalizeColumnList(array $columns): array
    {
        $normalized = [];
        foreach ($columns as $column) {
            $name = strtolower(trim((string) $column, " \t\n\r`\""));
            $name = preg_replace('/^.*\./', '', $name);
            if ($name !== '') {
                $normalized[] = $name;
            }
        }
        return array_values(array_unique($normalized));
    }

    /**
     * @return array<int,array<int,string>>|null
     */
    private static function runQuery(string $sql, array $params): ?array
    {
        if (self::connection() === null) {
            return null;
        }
        try {
            $result = @pg_query_params($GLOBALS['pg4wp_conn'], $sql, $params);
        } catch (Throwable $e) {
            return null;
        }
        if ($result === false) {
            return null;
        }
        $rows = pg_fetch_all($result, PGSQL_NUM);
        return is_array($rows) ? $rows : [];
    }
}
