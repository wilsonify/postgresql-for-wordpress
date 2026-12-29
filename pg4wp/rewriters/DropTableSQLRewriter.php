<?php

class DropTableSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());
        $pattern = '/^DROP\s+TABLE\s+(IF\s+EXISTS\s+)?(.+?)\s*;?$/is';
        if (!preg_match($pattern, $sql, $matches)) {
            return $sql;
        }
        $tables = [];
        foreach (SQLRewriteUtils::splitTopLevel($matches[2], ',') as $part) {
            $name = trim(trim($part), '`"\' ');
            if ($name === '') {
                continue;
            }
            $name = preg_replace('/\s+(?:RESTRICT|CASCADE)$/i', '', $name);
            $tables[] = trim($name, '`"\' ');
        }
        if (empty($tables)) {
            return $sql;
        }
        $statement = 'DROP TABLE ' . (!empty($matches[1]) ? 'IF EXISTS ' : '') . implode(', ', $tables);
        $sequences = [];
        foreach ($tables as $table) {
            $base = strpos($table, '.') !== false ? substr($table, strrpos($table, '.') + 1) : $table;
            $sequences[] = 'DROP SEQUENCE IF EXISTS ' . $base . '_seq;';
        }
        return rtrim($statement, ';') . ";\n" . implode("\n", $sequences);
    }
}
