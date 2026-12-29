<?php

class DescribeSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = $this->original();
        $table = $this->extractTableName($sql);
        if (!$table) {
            return 'SELECT NULL::text AS "Field" WHERE false';
        }
        return $this->generatePostgresDescribeTable($table);
    }

    /**
     * Extracts table name from a "DESCRIBE" / "DESC" SQL statement.
     */
    protected function extractTableName($sql)
    {
        $pattern = "/^(?:DESCRIBE|DESC)\s+['\"`]?([^'\"`\s;]+)['\"`]?/i";
        if (preg_match($pattern, trim($sql), $matches)) {
            return trim($matches[1], " \t\n\r\0\x0B;");
        }
        return null;
    }

    /**
     * Generates a PostgreSQL-compatible SQL query to mimic MySQL's "DESCRIBE".
     * Column names match MySQL ("Field", "Type", ...) because dbDelta reads them.
     */
    public function generatePostgresDescribeTable($tableName, $schema = "public")
    {
        $tableName = trim((string) $tableName, '`"');
        if (strpos($tableName, '.') !== false) {
            $tableName = substr($tableName, strrpos($tableName, '.') + 1);
        }
        $tableName = str_replace("'", "''", $tableName);
        return <<<SQL
            SELECT
                a.attname AS "Field",
                pg_catalog.format_type(a.atttypid, a.atttypmod) AS "Type",
                (CASE
                    WHEN a.attnotnull THEN 'NO'
                    ELSE 'YES'
                END) AS "Null",
                (CASE
                    WHEN i.indisprimary THEN 'PRI'
                    WHEN i.indisunique THEN 'UNI'
                    ELSE ''
                END) AS "Key",
                pg_catalog.pg_get_expr(ad.adbin, ad.adrelid) AS "Default",
                (CASE WHEN pg_catalog.pg_get_expr(ad.adbin, ad.adrelid) LIKE 'nextval(%' THEN 'auto_increment' ELSE '' END) AS "Extra"
            FROM pg_catalog.pg_attribute a
                LEFT JOIN pg_catalog.pg_attrdef ad ON (a.attrelid = ad.adrelid AND a.attnum = ad.adnum)
                LEFT JOIN pg_catalog.pg_index i ON (a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey))
                LEFT JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
                LEFT JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE a.attnum > 0
                AND NOT a.attisdropped
                AND c.relkind = 'r'::char
                AND n.nspname = '$schema'
                AND c.relname = '$tableName'
            ORDER BY a.attnum
        SQL;
    }
}
