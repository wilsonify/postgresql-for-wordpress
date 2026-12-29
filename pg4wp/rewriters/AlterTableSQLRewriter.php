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
        if ($this->isNoOpTableOption($bodyMatch)) {
            return 'SELECT 1';
        }
        $parts = SQLRewriteUtils::splitTopLevel($bodyMatch, ',');
        if (count($parts) > 1) {
            $statements = [];
            foreach ($parts as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $statements[] = $this->rewriteSingle($table, $part);
                }
            }
            return implode('; ', $statements);
        }
        return $this->rewriteSingle($table, $bodyMatch);
    }

    private function rewriteSingle(string $table, string $bodyMatch): string
    {
        return $this->rewriteIndex($table, $bodyMatch)
            ?? $this->rewritePrimaryKey($table, $bodyMatch)
            ?? $this->rewriteDropForeignKey($table, $bodyMatch)
            ?? $this->rewriteAddColumn($table, $bodyMatch)
            ?? $this->rewriteChangeColumn($table, $bodyMatch)
            ?? $this->rewriteModifyColumn($table, $bodyMatch)
            ?? $this->rewritePassThrough($table, $bodyMatch);
    }

    private function isNoOpTableOption(string $body): bool
    {
        return preg_match(
            '/^(?:ENGINE|TYPE|AUTO_INCREMENT|DEFAULT\s+CHARSET|CHARSET|COLLATE|ROW_FORMAT|AVG_ROW_LENGTH|MAX_ROWS|MIN_ROWS|CHECKSUM|PACK_KEYS|DELAY_KEY_WRITE|KEY_BLOCK_SIZE|COMMENT|COMPRESSION|ENCRYPTION|STATS_\w+|CONVERT\s+TO\s+CHARACTER\s+SET|CONVERT\s+TO\s+CHARSET|ORDER\s+BY|DISCARD\s+TABLESPACE|IMPORT\s+TABLESPACE)\b/i',
            $body
        ) === 1;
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
        if (preg_match('/^ADD\s+(UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?(?:INDEX|KEY)\s+(`?\w+`?)?\s*\((.*)\)$/is', $body, $im)) {
            $kind = strtoupper(trim($im[1] ?? ''));
            if ($kind === 'FULLTEXT' || $kind === 'SPATIAL') {
                return 'SELECT 1';
            }
            $unique = $kind === 'UNIQUE' ? 'UNIQUE ' : '';
            $index = trim($im[2] ?? '', '`"');
            if ($index === '') {
                $index = 'idx';
            }
            $columns = preg_replace(['/`/', '/"/', '/\(\d+\)/'], '', $im[3]);
            return "CREATE {$unique}INDEX IF NOT EXISTS {$table}_{$index} ON {$table} ({$columns})";
        }
        if (preg_match('/^ADD\s+CONSTRAINT\s+(`?\w+`?)\s+UNIQUE\s*\((.*)\)$/is', $body, $um)) {
            $name = trim($um[1], '`"');
            $columns = preg_replace(['/`/', '/"/', '/\(\d+\)/'], '', $um[2]);
            return "CREATE UNIQUE INDEX IF NOT EXISTS {$table}_{$name} ON {$table} ({$columns})";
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

    private function rewriteDropForeignKey(string $table, string $body): ?string
    {
        if (preg_match('/^DROP\s+FOREIGN\s+KEY\s+(`?\w+`?)$/is', $body, $fm)) {
            $name = trim($fm[1], '`"');
            return "ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name};";
        }
        return null;
    }

    private function rewriteAddColumn(string $table, string $body): ?string
    {
        if (!preg_match('/^ADD\s+(?:COLUMN\s+)?(.*)$/is', $body, $am)) {
            return null;
        }
        if (preg_match('/^(?:CONSTRAINT\s+\w+\s+)?(?:PRIMARY\s+KEY|UNIQUE|FOREIGN\s+KEY|CHECK|FULLTEXT|SPATIAL)\b/i', $am[1])) {
            return $this->rewritePassThrough($table, $body);
        }
        $colBody = $this->normalizeColumnDefinition($am[1]);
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
        $clauses = $this->typeClauses($old, $definition);
        if ($clauses !== '') {
            $sql .= " ALTER TABLE {$table} " . $clauses . ";";
        }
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
        $body = preg_replace('/\s+USING\s+(?:BTREE|HASH)/i', '', $body);
        $body = preg_replace('/^RENAME\s+(?:TO|AS)\s+/i', 'RENAME TO ', $body);
        return "ALTER TABLE {$table} " . $this->replaceTypesInText($body) . ';';
    }

    private function quoteIdentifier(string $name): string
    {
        $name = trim($name, '`"');
        $reserved = ['order', 'key', 'default', 'end', 'time', 'date', 'timestamp', 'group', 'user', 'select', 'from', 'where', 'table', 'limit', 'offset', 'desc', 'asc'];
        return in_array(strtolower($name), $reserved, true) ? '"' . $name . '"' : $name;
    }

    private function normalizeColumnDefinition(string $definition): string
    {
        $definition = trim($definition);
        $definition = preg_replace('/\s+AFTER\s+\S+/i', '', $definition);
        $definition = preg_replace('/\s+FIRST\b/i', '', $definition);
        $definition = preg_replace('/\s+UNSIGNED\b/i', '', $definition);
        $definition = preg_replace('/\s+ZEROFILL\b/i', '', $definition);
        $definition = preg_replace('/\s+CHARACTER SET\s+\w+/i', '', $definition);
        $definition = preg_replace('/\s+COLLATE\s+\w+/i', '', $definition);
        $definition = preg_replace('/\s+COMMENT\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i', '', $definition);
        $definition = $this->replaceTypesInText($definition);
        if (preg_match('/^(`?\w+`?)(\s+.*)$/s', $definition, $m)) {
            $col = $this->quoteIdentifier($m[1]);
            $definition = $col . $m[2];
        }
        return $definition;
    }

    private function replaceTypesInText(string $sql): string
    {
        $sql = preg_replace('/\b(bigint|int|integer|smallint|mediumint|tinyint)\b(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT\b/i', ' serial', $sql);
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
            ' boolean' => ' smallint',
            ' bool' => ' smallint',
            ' json' => ' jsonb',
            ' datetime' => ' timestamp',
            ' year' => ' integer',
        ];
        $sql = str_ireplace(array_keys($replacements), array_values($replacements), $sql);
        $sql = preg_replace('/\b(bigint|int|integer|smallint|double|decimal|float)\s*\(\s*\d+(?:\s*,\s*\d+)?\s*\)/i', '$1', $sql);
        $sql = preg_replace('/\bdouble\b(?!\s+precision)/i', 'double precision', $sql);
        $sql = preg_replace('/\b(?:var)?binary\s*\(\s*\d+\s*\)/i', 'bytea', $sql);
        $sql = preg_replace('/\bbit\s*\(\s*\d+\s*\)/i', 'smallint', $sql);
        $sql = preg_replace('/\b(?:tiny|medium|long)?(?:enum|set)\s*\((?:[^()\']|\'(?:[^\']|\'\')*\')*\)/i', 'text', $sql);
        $sql = str_ireplace("'0000-00-00 00:00:00'", 'now()', $sql);
        return preg_replace('/\bAUTO_INCREMENT\b/i', '', $sql);
    }

    private function extractType(string $definition): string
    {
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
