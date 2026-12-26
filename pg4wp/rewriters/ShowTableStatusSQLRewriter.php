<?php

class ShowTableStatusSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = $this->original();
        $schema = 'public';
        $like = null;

        if (preg_match("/SHOW\\s+TABLE\\s+STATUS(?:\\s+FROM\\s+`?([a-zA-Z0-9_]+)`?)?\\s+LIKE\\s+(['\"])(.*?)\\2/i", $sql, $m)) {
            if (!empty($m[1])) {
                $schema = $m[1];
            }
            $like = str_replace("''", "'", $m[3]);
        }

        $likeClause = '';
        if ($like !== null) {
            $likeClause = " AND cls.relname LIKE '" . str_replace("'", "''", $like) . "'";
        }
        $schema = str_replace("'", "''", $schema);

        return "SELECT
            'Postgres' AS \"Engine\",
            cls.relname AS \"Name\",
            NULL AS \"Version\",
            NULL AS \"Row_format\",
            GREATEST(ROUND(cls.reltuples), 0)::bigint AS \"Rows\",
            NULL AS \"Avg_row_length\",
            pg_relation_size(cls.oid) AS \"Data_length\",
            NULL AS \"Max_data_length\",
            pg_indexes_size(cls.oid) AS \"Index_length\",
            NULL AS \"Data_free\",
            NULL AS \"Auto_increment\",
            NULL AS \"Create_time\",
            NULL AS \"Update_time\",
            NULL AS \"Check_time\",
            'utf8mb4_unicode_ci' AS \"Collation\",
            NULL AS \"Checksum\",
            NULL AS \"Create_options\",
            obj_description(cls.oid) AS \"Comment\"
        FROM
            pg_class cls
        JOIN
            pg_namespace nsp ON cls.relnamespace = nsp.oid
        WHERE
            cls.relkind = 'r'
            AND nsp.nspname = '{$schema}'{$likeClause}
        ORDER BY
            cls.relname ASC";
    }
}
