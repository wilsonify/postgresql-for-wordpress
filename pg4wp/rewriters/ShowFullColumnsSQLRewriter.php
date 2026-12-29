<?php

class ShowFullColumnsSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = $this->original();
        $table = $this->extractTableNameFromShowColumns($sql);
        if (!$table) {
            return 'SELECT NULL::text AS "Field" WHERE false';
        }
        $result = $this->generatePostgresShowColumns($table);
        if (preg_match("/LIKE\s+'([^']*)'/i", $sql, $likeMatch)
            || preg_match('/LIKE\s+"([^"]*)"/i', $sql, $likeMatch)) {
            $pattern = str_replace("''", "'", $likeMatch[1]);
            $pattern = str_replace("'", "''", $pattern);
            $result = 'SELECT * FROM (' . $result . ') AS _pg4wp_cols WHERE "Field" LIKE \'' . $pattern . '\'';
        }
        return $result;
    }

    protected function extractTableNameFromShowColumns($sql)
    {
        $pattern = "/SHOW FULL COLUMNS (?:FROM|IN) ['\"`]?([^'\"`\s;]+)['\"`]?/i";
        if (preg_match($pattern, $sql, $matches)) {
            return trim($matches[1], " \t\n\r\0\x0B;");
        }
        return null;
    }

    public function generatePostgresShowColumns($tableName, $schema = "public")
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
                '' AS "Extra",
                'select,insert,update,references' AS "Privileges",
                d.description AS "Comment"
            FROM pg_catalog.pg_attribute a
                LEFT JOIN pg_catalog.pg_description d ON (a.attrelid = d.objoid AND a.attnum = d.objsubid)
                LEFT JOIN pg_catalog.pg_attrdef ad ON (a.attrelid = ad.adrelid AND a.attnum = ad.adnum)
                LEFT JOIN pg_catalog.pg_index i ON (a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey))
            WHERE a.attnum > 0
                AND NOT a.attisdropped
                AND a.attrelid = (
                    SELECT c.oid
                    FROM pg_catalog.pg_class c
                    LEFT JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                    WHERE c.relname = '$tableName'
                    AND n.nspname = '$schema'
                )
            ORDER BY a.attnum
        SQL;
    }
}
