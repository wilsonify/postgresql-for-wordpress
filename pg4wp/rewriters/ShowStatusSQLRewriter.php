<?php

class ShowStatusSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = $this->original();
        $filter = null;
        if (preg_match("/SHOW\\s+(?:GLOBAL\\s+|SESSION\\s+)?STATUS\\s+LIKE\\s+(['\"])(.*?)\\1/i", $sql, $matches)) {
            $filter = str_replace("''", "'", $matches[2]);
        }

        $rows = [
            'Threads_connected' => "(SELECT COUNT(*)::text FROM pg_stat_activity)",
            'Uptime' => "(EXTRACT(EPOCH FROM (now() - pg_postmaster_start_time())))::bigint::text",
            'Questions' => "(SELECT COALESCE(SUM(xact_commit + xact_rollback), 0)::text FROM pg_stat_database)",
            'Connections' => "(SELECT COALESCE(SUM(numbackends), 0)::text FROM pg_stat_database)",
        ];

        $selected = [];
        foreach ($rows as $name => $expression) {
            if ($filter === null || fnmatch(strtolower($filter), strtolower($name))) {
                $selected[] = "SELECT '{$name}' AS \"Variable_name\", {$expression} AS \"Value\"";
            }
        }

        if (empty($selected)) {
            return "SELECT NULL::text AS \"Variable_name\", NULL::text AS \"Value\" WHERE false";
        }

        return implode(' UNION ALL ', $selected);
    }
}
