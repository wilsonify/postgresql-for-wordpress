<?php

class TruncateSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());
        if (!preg_match('/^TRUNCATE\s+(?:TABLE\s+)?(.+?);?\s*$/is', $sql, $m)) {
            return $sql;
        }
        $tables = [];
        foreach (SQLRewriteUtils::splitTopLevel($m[1], ',') as $table) {
            $table = trim($table, " \t\n\r;`\"");
            if ($table !== '') {
                $tables[] = $table;
            }
        }
        if (empty($tables)) {
            return $sql;
        }
        return 'TRUNCATE TABLE ' . implode(', ', $tables) . ' RESTART IDENTITY';
    }
}
