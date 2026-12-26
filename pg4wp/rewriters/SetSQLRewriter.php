<?php

class SetSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());

        if (preg_match('/^SET\s+NAMES\b/i', $sql)) {
            return "SET NAMES 'utf8'";
        }

        if (preg_match('/^SET\s+(?:SESSION\s+|GLOBAL\s+)?(?:sql_mode|SQL_SAFE_UPDATES|FOREIGN_KEY_CHECKS|UNIQUE_CHECKS)\b/i', $sql)) {
            // These MySQL session settings have no PostgreSQL equivalent.
            // PostgreSQL has no MySQL SQL modes; returning a successful no-op
            // keeps plugins that save their preferences working.
            if (preg_match('/FOREIGN_KEY_CHECKS\s*=\s*([01])/i', $sql, $m)) {
                return ((int) $m[1] === 0 ? 'SET session_replication_role = replica' : 'SET session_replication_role = origin');
            }
            return 'SELECT 1';
        }

        if (preg_match('/^SET\s+(?:SESSION\s+|GLOBAL\s+)?time_zone\s*=\s*([\'"]?)([^\'";]+)\1/i', $sql, $m)) {
            $zone = trim($m[2]);
            if (strtoupper($zone) === 'UTC') {
                $zone = 'UTC';
            }
            $zone = str_replace("'", "''", $zone);
            return "SET TIME ZONE '$zone'";
        }

        if (preg_match('/^SET\s+autocommit\s*=\s*(0|1|ON|OFF)/i', $sql, $m)) {
            return ((strtoupper($m[1]) === '0' || strtoupper($m[1]) === 'OFF') ? 'START TRANSACTION' : 'COMMIT');
        }

        // Generic SET statement: PostgreSQL accepts many standard settings.
        return $sql;
    }
}
