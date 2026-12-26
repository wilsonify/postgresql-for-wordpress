<?php

class ShowColumnsSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = $this->original();

        $table = null;
        if (preg_match("/SHOW\s+(?:FULL\s+)?COLUMNS\s+(?:FROM|IN)\s+['\"`]?([^'\"`\s;]+)['\"`]?/i", $sql, $matches)) {
            $table = $matches[1];
        }

        if (!$table) {
            return 'SELECT NULL::text AS "Field" WHERE false';
        }

        $schema = 'public';
        $table_name = str_replace("'", "''", $table);
        $where = '';
        if (preg_match("/LIKE\s+(['\"])(.*?)\1/i", $sql, $matches)) {
            $pattern = str_replace("''", "'", $matches[2]);
            $pattern = str_replace("'", "''", $pattern);
            $where = " AND a.attname LIKE '$pattern'";
        }

        return <<<SQL
            SELECT
                a.attname AS "Field",
                pg_catalog.format_type(a.atttypid, a.atttypmod) AS "Type",
                (CASE WHEN a.attnotnull THEN 'NO' ELSE 'YES' END) AS "Null",
                (CASE
                    WHEN i.indisprimary THEN 'PRI'
                    WHEN i.indisunique THEN 'UNI'
                    ELSE ''
                END) AS "Key",
                pg_catalog.pg_get_expr(ad.adbin, ad.adrelid) AS "Default",
                '' AS "Extra"
            FROM pg_catalog.pg_attribute a
                LEFT JOIN pg_catalog.pg_attrdef ad ON (a.attrelid = ad.adrelid AND a.attnum = ad.adnum)
                LEFT JOIN pg_catalog.pg_index i ON (a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey))
                LEFT JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
                LEFT JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE a.attnum > 0
                AND NOT a.attisdropped
                AND c.relkind = 'r'::char
                AND n.nspname = '$schema'
                AND c.relname = '$table_name'$where
            ORDER BY a.attnum
        SQL;
    }
}
