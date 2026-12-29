<?php

class SetSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());

        $result = $this->rewriteNames($sql)
            ?? $this->rewriteSessionSetting($sql)
            ?? $this->rewriteTimeZone($sql)
            ?? $this->rewriteAutocommit($sql)
            ?? $this->rewriteUnknownSessionVariable($sql);

        return $result ?? $sql;
    }

    private function rewriteNames(string $sql): ?string
    {
        if (preg_match('/^SET\s+NAMES\b/i', $sql)) {
            return "SET NAMES 'utf8'";
        }
        return null;
    }

    private function rewriteSessionSetting(string $sql): ?string
    {
        $normalized = preg_replace('/^(SET\s+(?:SESSION\s+|GLOBAL\s+|@@(?:SESSION\.|GLOBAL\.)?)?)@@?(?:SESSION\.|GLOBAL\.)?/i', '$1', $sql);
        if (!preg_match('/^SET\s+(?:SESSION\s+|GLOBAL\s+)?(?:sql_mode|SQL_SAFE_UPDATES|SQL_BIG_SELECTS|MAX_JOIN_SIZE|SQL_NOTES|SQL_AUTO_IS_NULL|SQL_QUOTE_SHOW_CREATE|SQL_WARNINGS|GROUP_CONCAT_MAX_LEN|FOREIGN_KEY_CHECKS|UNIQUE_CHECKS)\b/i', $normalized)) {
            return null;
        }
        $sql = $normalized;
        // These MySQL session settings have no PostgreSQL equivalent.
        // PostgreSQL has no MySQL SQL modes; returning a successful no-op
        // keeps plugins that save their preferences working.
        if (preg_match('/FOREIGN_KEY_CHECKS\s*=\s*([01])/i', $sql, $m)) {
            return (int) $m[1] === 0 ? 'SET session_replication_role = replica' : 'SET session_replication_role = origin';
        }
        return 'SELECT 1';
    }

    private function rewriteTimeZone(string $sql): ?string
    {
        $sql = preg_replace('/^(SET\s+(?:SESSION\s+|GLOBAL\s+)?)@@(?:SESSION\.|GLOBAL\.)?/i', '$1', $sql);
        if (!preg_match('/^SET\s+(?:SESSION\s+|GLOBAL\s+)?[`"]?time_zone[`"]?\s*:?=\s*([\'"]?)([^\'";]+)\\1/i', $sql, $m)) {
            return null;
        }
        $zone = trim($m[2]);
        if (strtoupper($zone) === 'UTC') {
            $zone = 'UTC';
        }
        $zone = str_replace("'", "''", $zone);
        return "SET TIME ZONE '$zone'";
    }

    private function rewriteAutocommit(string $sql): ?string
    {
        if (!preg_match('/^SET\s+autocommit\s*=\s*(0|1|ON|OFF)/i', $sql, $m)) {
            return null;
        }
        return strtoupper($m[1]) === '0' || strtoupper($m[1]) === 'OFF' ? 'START TRANSACTION' : 'COMMIT';
    }

    private function rewriteUnknownSessionVariable(string $sql): ?string
    {
        if (preg_match('/^SET\s+(?:SESSION\s+|GLOBAL\s+)?TRANSACTION\s+ISOLATION\s+LEVEL\s+(READ\s+UNCOMMITTED|READ\s+COMMITTED|REPEATABLE\s+READ|SERIALIZABLE)/i', $sql, $tm)) {
            return 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL ' . strtoupper(preg_replace('/\s+/', ' ', $tm[1]));
        }
        $sql = preg_replace('/^(SET\s+(?:SESSION\s+|GLOBAL\s+)?)@@(?:SESSION\.|GLOBAL\.)?/i', '$1', $sql);
        if (!preg_match('/^SET\s+(?:SESSION\s+|GLOBAL\s+)([a-z_]\w*)/i', $sql, $sm)) {
            return null;
        }
        $pgVars = ['search_path', 'timezone', 'time_zone', 'statement_timeout', 'lock_timeout', 'work_mem', 'client_encoding', 'datestyle', 'standard_conforming_strings', 'session_replication_role'];
        if (!in_array(strtolower($sm[1]), $pgVars, true)) {
            return 'SELECT 1';
        }
        return null;
    }
}
