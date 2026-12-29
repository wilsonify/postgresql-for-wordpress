<?php

class OptimizeTableSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());
        if (preg_match('/^OPTIMIZE\s+TABLE\s+(.+?)\s*;?$/is', $sql, $m)) {
            $tables = [];
            foreach (SQLRewriteUtils::splitTopLevel($m[1], ',') as $part) {
                $name = trim(trim($part), '`"\' ');
                if ($name !== '') {
                    $tables[] = $name;
                }
            }
            if (!empty($tables)) {
                return 'VACUUM ' . implode(', ', $tables);
            }
        }
        return str_replace('OPTIMIZE TABLE', 'VACUUM', $sql);
    }
}
