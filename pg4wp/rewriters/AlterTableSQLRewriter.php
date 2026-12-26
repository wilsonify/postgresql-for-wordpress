<?php

class AlterTableSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());
        $sql = preg_replace('/\s+USING\s+(?:BTREE|HASH)/i', '', $sql);
        $sql = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP(?:\s*\(\s*\d*\s*\))?/i', '', $sql);
        $sql = preg_replace('/\s+CHARACTER SET\s+[a-zA-Z0-9_]+/i', '', $sql);
        $sql = preg_replace('/\s+COLLATE\s+[a-zA-Z0-9_]+/i', '', $sql);
        $sql = preg_replace('/\s+COMMENT\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i', '', $sql);

        // Extract table name once.
        if (!preg_match('/^ALTER\s+TABLE\s+(`?[a-zA-Z0-9_.]+`?)\s+(.*)$/is', $sql, $m)) {
            return $sql;
        }
        $table = trim($m[1], '`"');
        $body = trim($m[2]);

        // ADD INDEX / ADD UNIQUE INDEX / ADD KEY / ADD UNIQUE KEY.
        if (preg_match('/^ADD\s+(UNIQUE\s+)?(?:INDEX|KEY)\s+(`?[a-zA-Z0-9_]+`?)?\s*(?:USING\s+\w+\s*)?\((.*)\)\s*;?$/is', $body, $im)) {
            $unique = trim($im[1]) !== '' ? 'UNIQUE ' : '';
            $index = trim($im[2], '`"');
            if ($index === '') {
                $index = 'idx';
            }
            $columns = preg_replace(['/`/', '/"/', '/\(\d+\)/'], '', $im[3]);
            return "CREATE {$unique}INDEX IF NOT EXISTS {$table}_{$index} ON {$table} ({$columns})";
        }

        // DROP INDEX / DROP KEY.
        if (preg_match('/^(?:DROP\s+(?:INDEX|KEY))\s+(`?[a-zA-Z0-9_]+`?)\s*;?$/is', $body, $dm)) {
            $index = trim($dm[1], '`"');
            return "DROP INDEX IF EXISTS {$table}_{$index}";
        }

        // DROP PRIMARY KEY.
        if (preg_match('/^DROP\s+PRIMARY\s+KEY\s*;?$/is', $body)) {
            return "ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_pkey;";
        }

        // ADD PRIMARY KEY.
        if (preg_match('/^ADD\s+PRIMARY\s+KEY\s*(?:`?[a-zA-Z0-9_]+`?\s*)?\((.*)\)\s*;?$/is', $body, $pm)) {
            $columns = preg_replace(['/`/', '/"/'], '', $pm[1]);
            return "ALTER TABLE {$table} ADD PRIMARY KEY ({$columns});";
        }

        // ADD [COLUMN].
        if (preg_match('/^ADD\s+(?:COLUMN\s+)?(.*)$/is', $body, $am)) {
            $colBody = $this->normalizeColumnDefinition($am[1]);
            // PostgreSQL: ADD COLUMN [IF NOT EXISTS]. Strip AFTER/FIRST.
            $colBody = preg_replace('/\s+(?:AFTER\s+\S+|FIRST)\s*;?$/i', '', $colBody);
            return 'ALTER TABLE ' . $table . ' ADD COLUMN ' . rtrim($colBody, "; \t\n\r") . ';';
        }

        // CHANGE [COLUMN] old new type...
        if (preg_match('/^CHANGE\s+(?:COLUMN\s+)?(`?[a-zA-Z0-9_]+`?)\s+(`?[a-zA-Z0-9_]+`?)\s+(.*)$/is', $body, $cm)) {
            $old = trim($cm[1], '`"');
            $new = trim($cm[2], '`"');
            $definition = $this->normalizeColumnDefinition($new . ' ' . $cm[3]);
            $definition = preg_replace('/\s+(?:AFTER\s+\S+|FIRST)\s*;?$/i', '', $definition);
            $newName = $this->quoteIdentifier($new);
            $parts = preg_split('/\s+/', trim($definition), 2);
            if (count($parts) === 2) {
                $definition = $newName . ' ' . $parts[1];
            }
            $sql = "ALTER TABLE {$table} ALTER COLUMN {$old} TYPE " . $this->extractType($definition) . ";";
            $sql .= " ALTER TABLE {$table} " . $this->typeClauses($table, $old, $definition, true) . ";";
            if ($old !== $new) {
                $sql .= " ALTER TABLE {$table} RENAME COLUMN {$old} TO {$newName};";
            }
            return $sql;
        }

        // MODIFY [COLUMN] col type...
        if (preg_match('/^MODIFY\s+(?:COLUMN\s+)?(`?[a-zA-Z0-9_]+`?)\s+(.*)$/is', $body, $mm)) {
            $col = trim($mm[1], '`"');
            $definition = $this->normalizeColumnDefinition($col . ' ' . $mm[2]);
            $definition = preg_replace('/\s+(?:AFTER\s+\S+|FIRST)\s*;?$/i', '', $definition);
            $type = $this->extractType($definition);
            $sql = "ALTER TABLE {$table} ALTER COLUMN {$col} TYPE {$type}";
            $clauses = $this->typeClauses($table, $col, $definition, false);
            if ($clauses !== '') {
                $sql .= ', ' . $clauses;
            }
            return $sql . ';';
        }

        // ALTER COLUMN ... SET DEFAULT ... / DROP DEFAULT / TYPE ...
        if (preg_match('/^ALTER\s+COLUMN\s+/i', $body)) {
            $body = $this->replaceTypesInText($body);
            return "ALTER TABLE {$table} {$body}";
        }

        // Generic pass-through after type cleanup.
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
        $definition = preg_replace('/\s+CHARACTER SET\s+[a-zA-Z0-9_]+/i', '', $definition);
        $definition = preg_replace('/\s+COLLATE\s+[a-zA-Z0-9_]+/i', '', $definition);
        $definition = preg_replace('/\s+COMMENT\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i', '', $definition);
        $definition = $this->replaceTypesInText($definition);
        // Quote reserved column names at the start.
        if (preg_match('/^(`?[a-zA-Z0-9_]+`?)(\s+.*)$/s', $definition, $m)) {
            $col = $this->quoteIdentifier($m[1]);
            $definition = $col . $m[2];
        }
        return $definition;
    }

    private function replaceTypesInText(string $sql): string
    {
        $replacements = [
            ' tinytext' => ' text',
            ' mediumtext' => ' text',
            ' longtext' => ' text',
            ' mediumblob' => ' bytea',
            ' longblob' => ' bytea',
            ' tinyblob' => ' bytea',
            ' blob' => ' bytea',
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
        $sql = preg_replace('/\bAUTO_INCREMENT\b/i', '', $sql);
        return $sql;
    }

    private function extractType(string $definition): string
    {
        // Definition starts with column name, then type (possibly varchar(10)).
        if (preg_match('/^`?"?[a-zA-Z0-9_]+`?"?\s+([a-zA-Z]+(?:\s+precision)?(?:\s*\([^)]*\))?)/', $definition, $m)) {
            return $m[1];
        }
        return 'text';
    }

    private function typeClauses(string $table, string $column, string $definition, bool $includeType): string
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
