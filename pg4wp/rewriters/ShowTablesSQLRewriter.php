<?php

class ShowTablesSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $schema = 'public';
        $sql = $this->original();

        $where = "schemaname = '$schema'";

        // SHOW TABLES LIKE 'pattern' -> filter pg_tables by table name.
        if (preg_match("/SHOW\s+TABLES\s+LIKE\s+(['\"])(.*?)\\1/i", $sql, $matches)) {
            $pattern = str_replace("''", "'", $matches[2]);
            $pattern = str_replace("'", "''", $pattern);
            $where .= " AND tablename LIKE '$pattern'";
        }

        return "SELECT tablename FROM pg_tables WHERE $where";
    }
}
