<?php

class AlterTableSQLRewriter extends AbstractSQLRewriter
{
    private const AFTER_PATTERN = '/\s+(?:AFTER\s+\S+|FIRST)\s*;?$/i';
    private const TEXT_TYPE = ' text';
    private const BYTEA_TYPE = ' bytea';

    public function rewrite(): string
    {
        $sql = $this->normalizeSql(trim($this->original()));
        if (!preg_match('/^ALTER\s+TABLE\s+(`?[\w.]+`?)\s+(.*)$/is', $sql, $m)) {
            return $sql;
        }
        $table = trim($m[1], '`"');
        $body = trim($m[2]);
        $bodyMatch = rtrim($body, " \t\n\r;");

        return $this->rewriteIndex($table, $bodyMatch)
            ?? $this->rewritePrimaryKey($table, $bodyMatch)
            ?? $this->rewriteAddColumn($table, $bodyMatch)
            ?? $this->rewriteChangeColumn($table, $bodyMatch)
            ?? $this->rewriteModifyColumn($table, $bodyMatch)
            ?? $this->rewritePassThrough($table, $body);
    }

    private function normalizeSql(string $sql): string
    {
        $sql = preg_replace('/\s+USING\s+(?:BTREE|HASH)/i', '', $sql);
        $sql = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP(?:\s*\(\s*\d*\s*\))?/i', '', $sql);
        $sql = preg_replace('/\s+CHARACTER SET\s+\w+/i', '', $sql);
        $sql = preg_replace('/\s+COLLATE\s+\w+/i', '', $sql);
        return preg_replace('/\s+COMMENT\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i', '', $sql);
    }

    private function rewriteIndex(string $table, string $body): ?string
    {
        if (preg_match('/^ADD\s+(UNIQUE\s+)?(?:INDEX|KEY)\s+(`?\w+`?)?\s*\((.*)\)$/is', $body, $im)) {
            $unique = trim($im[1]) !== '' ? 'UNIQUE ' : '';
            $index = trim($im[2], '`"');
            if ($index === '') {
                $index = 'idx';
            }
            $columns = preg_replace(['/`/', '/"/', '/\(\d+\)/'], '', $im[3]);
            return "CREATE {$unique}INDEX IF NOT EXISTS {$table}_{$index} ON {$table} ({$columns})";
        }
        if (preg_match('/^DROP\s+(?:INDEX|KEY)\s+(`?\w+`?)$/is', $body, $dm)) {
            $index = trim($dm[1], '`"');
            return "DROP INDEX IF EXISTS {$table}_{$index}";
        }
        return null;
    }

    private function rewritePrimaryKey(string $table, string $body): ?string
    {
        if (preg_match('/^DROP\s+PRIMARY\s+KEY$/is', $body)) {
            return "ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_pkey;";
        }
        if (preg_match('/^ADD\s+PRIMARY\s+KEY\s*(?:`?\w+`?\s*)?\((.*)\)$/is', $body, $pm)) {
            $columns = preg_replace(['/`/', '/"/'], '', $pm[1]);
            return "ALTER TABLE {$table} ADD PRIMARY KEY ({$columns});";
        }
        return null;
    }

    private function rewriteAddColumn(string $table, string $body): ?string
    {
        if (!preg_match('/^ADD\s+(?:COLUMN\s+)?(.*)$/is', $body, $am)) {
            return null;
        }
        $colBody = $this->normalizeColumnDefinition($am[1]);
        // PostgreSQL: ADD COLUMN [IF NOT EXISTS]. Strip AFTER/FIRST.
        $colBody = preg_replace(self::AFTER_PATTERN, '', $colBody);
        return 'ALTER TABLE ' . $table . ' ADD COLUMN ' . rtrim($colBody, "; \t\n\r") . ';';
    }

    private function rewriteChangeColumn(string $table, string $body): ?string
    {
        if (!preg_match('/^CHANGE\s+(?:COLUMN\s+)?(`?\w+`?)\s+(`?\w+`?)\s+(.*)$/is', $body, $cm)) {
            return null;
        }
        $old = trim($cm[1], '`"');
        $new = trim($cm[2], '`"');
        $definition = $this->normalizeColumnDefinition($new . ' ' . $cm[3]);
        $definition = preg_replace(self::AFTER_PATTERN, '', $definition);
        $newName = $this->quoteIdentifier($new);
        $parts = preg_split('/\s+/', trim($definition), 2);
        if (count($parts) === 2) {
            $definition = $newName . ' ' . $parts[1];
        }
        $sql = "ALTER TABLE {$table} ALTER COLUMN {$old} TYPE " . $this->extractType($definition) . ";";
        $sql .= " ALTER TABLE {$table} " . $this->typeClauses($old, $definition) . ";";
        if ($old !== $new) {
            $sql .= " ALTER TABLE {$table} RENAME COLUMN {$old} TO {$newName};";
        }
        return $sql;
    }

    private function rewriteModifyColumn(string $table, string $body): ?string
    {
        if (!preg_match('/^MODIFY\s+(?:COLUMN\s+)?(`?\w+`?)\s+(.*)$/is', $body, $mm)) {
            return null;
        }
        $col = trim($mm[1], '`"');
        $definition = $this->normalizeColumnDefinition($col . ' ' . $mm[2]);
        $definition = preg_replace(self::AFTER_PATTERN, '', $definition);
        $type = $this->extractType($definition);
        $sql = "ALTER TABLE {$table} ALTER COLUMN {$col} TYPE {$type}";
        $clauses = $this->typeClauses($col, $definition);
        if ($clauses !== '') {
            $sql .= ', ' . $clauses;
        }
        return $sql . ';';
    }

    private function rewritePassThrough(string $table, string $body): string
    {
        return "ALTER TABLE {$table} " . $this->replaceTypesInText($body);
    }

    private function quoteIdentifier(string $name): string
    {
        $name = trim($name, '`"');
        $reserved = ['order', 'key', 'default', 'end', 'time', 'date', 'timestamp', 'group', 'user', 'select', 'from', 'where', 'table', 'limit', 'offset', 'desc', 'asc'];
        return in_array(strtolower($name), $reserved, true) ? '"' . $name . '"' : $name;
    }

    private function normalizeColumnDefinition(string $definition): string
    {
        // Remove table-level index/constraint fragments that dbDelta can put in
        // an ADD COLUMN statement by mistake.
        $definition = trim($definition);
        $definition = preg_replace('/\s+AFTER\s+\S+/i', '', $definition);
        $definition = preg_replace('/\s+FIRST\b/i', '', $definition);
        $definition = preg_replace('/\s+UNSIGNED\b/i', '', $definition);
        $definition = preg_replace('/\s+ZEROFILL\b/i', '', $definition);
        $definition = preg_replace('/\s+CHARACTER SET\s+\w+/i', '', $definition);
        $definition = preg_replace('/\s+COLLATE\s+\w+/i', '', $definition);
        $definition = preg_replace('/\s+COMMENT\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i', '', $definition);
        $definition = $this->replaceTypesInText($definition);
        // Quote reserved column names at the start.
        if (preg_match('/^(`?\w+`?)(\s+.*)$/s', $definition, $m)) {
            $col = $this->quoteIdentifier($m[1]);
            $definition = $col . $m[2];
        }
        return $definition;
    }

    private function replaceTypesInText(string $sql): string
    {
        $replacements = [
            ' tinytext' => self::TEXT_TYPE,
            ' mediumtext' => self::TEXT_TYPE,
            ' longtext' => self::TEXT_TYPE,
            ' mediumblob' => self::BYTEA_TYPE,
            ' longblob' => self::BYTEA_TYPE,
            ' tinyblob' => self::BYTEA_TYPE,
            ' blob' => self::BYTEA_TYPE,
            ' tinyint' => ' smallint',
            ' mediumint' => ' integer',
            ' datetime' => ' timestamp',
            ' year' => ' integer',
        ];
        $sql = str_ireplace(array_keys($replacements), array_values($replacements), $sql);
        $sql = preg_replace('/\b(bigint|int|integer|smallint|double|decimal|float)\s*\(\s*\d+(?:\s*,\s*\d+)?\s*\)/i', '$1', $sql);
        $sql = preg_replace('/\bdouble\b(?!\s+precision)/i', 'double precision', $sql);
        $sql = preg_replace('/\b(?:var)?binary\s*\(\s*\d+\s*\)/i', 'bytea', $sql);
        $sql = preg_replace('/\bbit\s*\(\s*\d+\s*\)/i', 'smallint', $sql);
        $sql = preg_replace("/\\b(?:tiny|medium|long)?(?:enum|set)\\s*\\((?:[^()']|'(?:[^']|'')*')*\\)/i", 'text', $sql);
        $sql = str_ireplace("'0000-00-00 00:00:00'", 'now()', $sql);
        return preg_replace('/\bAUTO_INCREMENT\b/i', '', $sql);
    }

    private function extractType(string $definition): string
    {
        // Definition starts with column name, then type (possibly varchar(10)).
        if (preg_match('/^`?"?\w+`?"?\s+([a-zA-Z]+(?:\s+precision)?(?:\s*\([^)]*\))?)/', $definition, $m)) {
            return $m[1];
        }
        return 'text';
    }

    private function typeClauses(string $column, string $definition): string
    {
        $clauses = [];
        if (preg_match('/\bNOT\s+NULL\b/i', $definition)) {
            $clauses[] = "ALTER COLUMN {$column} SET NOT NULL";
        } elseif (preg_match('/\bNULL\b/i', $definition)) {
            $clauses[] = "ALTER COLUMN {$column} DROP NOT NULL";
        }
        if (preg_match('/\bDEFAULT\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|[^\s,;]+)/i', $definition, $dm)) {
            $clauses[] = "ALTER COLUMN {$column} SET DEFAULT {$dm[1]}";
        } elseif (preg_match('/\bDEFAULT\s+NULL\b/i', $definition)) {
            $clauses[] = "ALTER COLUMN {$column} DROP DEFAULT";
        }
        return implode(', ', $clauses);
    }
}
