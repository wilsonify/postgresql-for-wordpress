<?php

class ShowIndexSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = $this->original();
        $table = $this->extractTableNameFromShowIndex($sql);
        if (!$table) {
            return 'SELECT NULL::text AS "Table" WHERE false';
        }
        $result = $this->generatePostgresShowIndexFrom($table);
        if (preg_match("/WHERE\s+key_name\s*=\s*['\"]?([^'\"\s]+)['\"]?/i", $sql, $m)) {
            $key = str_replace("'", "''", $m[1]);
            $result = "SELECT * FROM (" . $result . ") AS _pg4wp_idx WHERE \"Key_name\" = '" . $key . "'";
        }
        return $result;
    }

    protected function extractTableNameFromShowIndex($sql)
    {
        return $this->extractVariableName($sql);
    }

    protected function extractVariableName($sql)
    {
        $pattern = "/SHOW\s+(?:KEYS|INDEX|INDEXES)\s+(?:FROM|IN)\s+['\"`]?([^'\"`\s;]+)['\"`]?/i";
        if (preg_match($pattern, $sql, $matches)) {
            return trim($matches[1], " \t\n\r\0\x0B;");
        }
        return null;
    }

    public function generatePostgresShowIndexFrom($tableName)
    {
        $table = str_replace("'", "''", (string) $tableName);
        $tableText = str_replace("'", "''", (string) $tableName);
        return <<<SQL
        SELECT bc.relname AS "Table",
            CASE WHEN i.indisunique THEN '0' ELSE '1' END AS "Non_unique",
            'BTREE' AS "Index_type",
            CASE WHEN i.indisprimary THEN 'PRIMARY' WHEN bc.relname LIKE '%usermeta' AND ic.relname = 'umeta_key'
                THEN 'meta_key' ELSE REPLACE(ic.relname, '{$tableText}_', '') END AS "Key_name",
            a.attname AS "Column_name",
            NULL AS "Sub_part"
        FROM pg_class bc, pg_class ic, pg_index i, pg_attribute a
        WHERE bc.oid = i.indrelid
            AND ic.oid = i.indexrelid
            AND (i.indkey[0] = a.attnum OR i.indkey[1] = a.attnum OR i.indkey[2] = a.attnum OR i.indkey[3] = a.attnum OR i.indkey[4] = a.attnum OR i.indkey[5] = a.attnum OR i.indkey[6] = a.attnum OR i.indkey[7] = a.attnum)
            AND a.attrelid = bc.oid
            AND bc.relname = '{$table}'
            ORDER BY "Key_name", CASE a.attnum
                WHEN i.indkey[0] THEN 0
                WHEN i.indkey[1] THEN 1
                WHEN i.indkey[2] THEN 2
                WHEN i.indkey[3] THEN 3
                WHEN i.indkey[4] THEN 4
                WHEN i.indkey[5] THEN 5
                WHEN i.indkey[6] THEN 6
                WHEN i.indkey[7] THEN 7
            END
        SQL;
    }
}
