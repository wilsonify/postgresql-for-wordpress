<?php

class ShowStatusSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = $this->original();
        $variable = null;
        if (preg_match("/SHOW\s+(?:GLOBAL\s+|SESSION\s+)?STATUS\s+LIKE\s+(['\"])(.*?)\\1/i", $sql, $matches)) {
            $variable = str_replace("''", "'", $matches[2]);
        }

        // WordPress and plugins mostly use SHOW STATUS to read server
        // information. PostgreSQL exposes pg_stat_activity but not the MySQL
        // variable names, so return an empty but correctly shaped result.
        if ($variable !== null) {
            $escaped = str_replace("'", "''", $variable);
            return "SELECT NULL::text AS \"Variable_name\", NULL::text AS \"Value\" WHERE false";
        }

        return "SELECT NULL::text AS \"Variable_name\", NULL::text AS \"Value\" WHERE false";
    }
}
