<?php

class CreateTableSQLRewriter extends AbstractSQLRewriter
{
    private const TEXT = ' text';
    private $stringReplacements = [
        ' tinytext'        => self::TEXT,
        ' mediumtext'    => self::TEXT,
        ' longtext'        => self::TEXT,
        ' blob'            => ' bytea',
        ' tinyblob'        => ' bytea',
        ' mediumblob'    => ' bytea',
        ' longblob'        => ' bytea',
        ' unsigned'        => ' ',
        ' zerofill'        => ' ',
        'gmt datetime NOT NULL default \'0000-00-00 00:00:00\''    => 'gmt timestamp NOT NULL DEFAULT timezone(\'gmt\'::text, now())',
        'default \'0000-00-00 00:00:00\''    => 'DEFAULT now()',
        '\'0000-00-00 00:00:00\''    => 'now()',
        ' datetime'        => ' timestamp',
        ' DEFAULT CHARACTER SET utf8mb4' => '',
        ' DEFAULT CHARACTER SET utf8'    => '',
        ' enum(\'0\',\'1\')'    => ' smallint',
        ' COLLATE utf8mb4_unicode_520_ci'    => '',
        ' COLLATE utf8_general_ci'    => '',
        ' CHARACTER SET utf8' => '',
        ' DEFAULT CHARSET=utf8' => '',
        ' tinyint'        => ' smallint',
        ' mediumint'    => ' integer',
        ' year'            => ' integer',
    ];

    public function rewrite(): string
    {
        $sql = trim($this->original());

        // Normalize CREATE TABLE name and make all creates idempotent.
        $pattern = '/CREATE TABLE\s+(IF NOT EXISTS\s+)?([`"\']?[a-zA-Z0-9_.]+[`"\']?)\s*\(/i';
        if (!preg_match($pattern, $sql, $tableMatches)) {
            return $sql;
        }
        $table = trim($tableMatches[2], '`"\'');
        $table = str_replace('.', '_', $table);

        $sql = preg_replace($pattern, 'CREATE TABLE IF NOT EXISTS ' . $tableMatches[2] . ' (', $sql, 1);

        $sql = trim($sql);
        if (substr($sql, -1) !== ';') {
            $sql .= ';';
        }

        // Remove MySQL table options after the closing parenthesis.
        $sql = preg_replace('/\)\s*(?:ENGINE|TYPE)\s*=\s*[^\s;]+/i', ')', $sql);
        $sql = preg_replace('/\s+AUTO_INCREMENT\s*=\s*\d+/i', '', $sql);
        $sql = preg_replace('/\s+DEFAULT\s+CHARSET\s*=\s*[a-zA-Z0-9_]+/i', '', $sql);
        $sql = preg_replace('/\s+CHARSET\s*=\s*[a-zA-Z0-9_]+/i', '', $sql);
        $sql = preg_replace('/\s+COLLATE\s*=\s*[a-zA-Z0-9_]+/i', '', $sql);
        $sql = preg_replace('/\s+ROW_FORMAT\s*=\s*[a-zA-Z0-9_]+/i', '', $sql);
        $sql = preg_replace('/\s+COMMENT\s*=\s*(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i', '', $sql);

        // Translate types and some other replacements
        $sql = str_ireplace(
            array_keys($this->stringReplacements),
            array_values($this->stringReplacements),
            $sql
        );

        $sql = preg_replace('/\bdouble\b(?!\s+precision)/i', 'double precision', $sql);
        $sql = preg_replace('/\s+CHARACTER SET\s+[a-zA-Z0-9_]+/i', '', $sql);
        $sql = preg_replace('/\s+COLLATE\s+[a-zA-Z0-9_]+/i', '', $sql);
        $sql = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP(?:\s*\(\s*\d*\s*\))?/i', '', $sql);
        $sql = preg_replace('/\s+USING\s+(?:BTREE|HASH)/i', '', $sql);
        $sql = preg_replace('/\s+COMMENT\s+(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i', '', $sql);

        // General enum(...) / set(...) columns: store as text.
        $sql = preg_replace("/\b(?:tiny|medium|long)?(?:enum|set)\s*\((?:[^()']|'(?:[^']|'')*')*\)/i", 'text', $sql);

        // Numeric and auto-increment types.
        $sql = $this->rewriteNumericType($sql);
        $sql = $this->rewriteBinaryTypes($sql);
        $sql = $this->rewriteColumnsWithProtectedNames($sql);

        // Support inline KEY / INDEX / UNIQUE KEY entries.
        $pattern = '/,\s*(UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s+(`[^`]+`|"[^"]+"|[a-zA-Z0-9_]+)\s*\(((?:[^()]|\([^)]*\))*)\)/i';
        if (preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $unique = strtoupper(trim($match[1])) === 'UNIQUE' ? 'UNIQUE ' : '';
                $index = trim($match[2], '`"');
                $columns = $match[3];
                $columns = preg_replace(['/`/', '/"/', '/\(\d+\)/'], '', $columns);
                $indexName = $table . '_' . $index;
                $sql .= "\nCREATE {$unique}INDEX IF NOT EXISTS $indexName ON $table ($columns);";
            }
        }
        $sql = preg_replace($pattern, '', $sql);

        // Inline UNIQUE constraints that did not use the KEY word.
        $sql = preg_replace('/PRIMARY KEY\s+[a-zA-Z0-9_]+\s*\((.*?)\)/i', 'PRIMARY KEY ($1)', $sql);

        // Remove constraint names that PostgreSQL does not need.
        $sql = preg_replace('/\bCONSTRAINT\s+`?[a-zA-Z0-9_]+`?\s+(PRIMARY KEY|UNIQUE)\b/i', '$1', $sql);

        return $sql;
    }

    private function rewriteNumericType($sql)
    {
        // Remove MySQL display widths: int(11), bigint(20), decimal(10,2).
        $pattern = '/\b(bigint|int|integer|smallint|mediumint|tinyint|double|decimal|float)\s*\(\s*\d+(?:\s*,\s*\d+)?\s*\)/i';
        $sql = preg_replace($pattern, '$1', $sql);

        // Auto increment -> serial types.
        $patterns = [
            '/\bbigint\b(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT\b/i' => 'bigserial',
            '/\b(?:int|integer)\b(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT\b/i' => 'serial',
            '/\bsmallint\b(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT\b/i' => 'smallserial',
            '/\b(?:mediumint|tinyint|numeric|decimal)\b(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT\b/i' => 'serial',
        ];
        foreach ($patterns as $pattern => $replacement) {
            $sql = preg_replace($pattern, $replacement, $sql);
        }
        // AUTO_INCREMENT remaining after type (comma/space before) is handled.
        $sql = preg_replace('/\bAUTO_INCREMENT\b/i', '', $sql);

        // MySQL integer boolean default values work as smallint.
        return $sql;
    }

    private function rewriteBinaryTypes(string $sql): string
    {
        $sql = preg_replace('/\b(?:var)?binary\s*\(\s*\d+\s*\)/i', 'bytea', $sql);
        $sql = preg_replace('/\bbit\s*\(\s*\d+\s*\)/i', 'smallint', $sql);
        return $sql;
    }

    private function rewriteColumnsWithProtectedNames($sql)
    {
        if (preg_match('/^(CREATE TABLE IF NOT EXISTS|CREATE TABLE|ALTER TABLE)\s+([^\s]+)\s*\((.*)\)(.*)$/is', $sql, $matches)) {
            $prefix = $matches[1] . ' ' . $matches[2] . ' (';
            $columnsAndKeys = $matches[3];
            $suffix = ')' . $matches[4];

            $regex = '/(?:^|\s*,\s*)(\b(?:timestamp|date|time|default|end)\b)\s*(?=\s+\w+)/i';
            $callback = function ($matches) {
                $whitespace = str_replace($matches[1], '', $matches[0]);
                return $whitespace . '"' . $matches[1] . '"';
            };
            $columnsAndKeys = preg_replace_callback($regex, $callback, $columnsAndKeys);
            return $prefix . $columnsAndKeys . $suffix;
        }

        return $sql;
    }
}
