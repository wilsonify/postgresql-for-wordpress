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
        if (preg_match('/WHERE\s+[`"]?Key_name[`"]?\s*=\s*([\'"])(.*?)\1/i', $sql, $m)) {
            $key = str_replace("''", "'", $m[2]);
            $key = str_replace("'", "''", $key);
            $result = 'SELECT * FROM (' . $result . ') AS _pg4wp_idx WHERE "Key_name" = \'' . $key . '\'';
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
        $schema = 'public';
        $tableText = str_replace("'", "''", (string) $tableName);
        return <<<SQL
        SELECT bc.relname AS "Table",
            CASE WHEN i.indisunique THEN '0' ELSE '1' END AS "Non_unique",
            CASE WHEN i.indisprimary THEN 'PRIMARY'
                WHEN bc.relname LIKE '%usermeta' AND ic.relname = 'umeta_key' THEN 'meta_key'
                ELSE REPLACE(ic.relname, '{$tableText}_', '') END AS "Key_name",
            k.ord::integer AS "Seq_in_index",
            a.attname AS "Column_name",
            CASE WHEN a.attcollation IS NOT NULL THEN 'A' ELSE NULL END AS "Collation",
            0::bigint AS "Cardinality",
            NULL AS "Sub_part",
            NULL AS "Packed",
            CASE WHEN a.attnotnull THEN '' ELSE 'YES' END AS "Null",
            'BTREE' AS "Index_type",
            '' AS "Comment",
            '' AS "Index_comment",
            'YES' AS "Visible",
            NULL AS "Expression"
        FROM pg_class bc
            JOIN pg_namespace n ON n.oid = bc.relnamespace
            JOIN pg_index i ON bc.oid = i.indrelid
            JOIN pg_class ic ON ic.oid = i.indexrelid
            JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord) ON TRUE
            JOIN pg_attribute a ON a.attrelid = bc.oid AND a.attnum = k.attnum
        WHERE bc.relname = '{$table}'
            AND n.nspname = '{$schema}'
        ORDER BY "Key_name", k.ord
        SQL;
    }
}
