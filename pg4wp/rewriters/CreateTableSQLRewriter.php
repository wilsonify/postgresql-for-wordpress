<?php

class CreateTableSQLRewriter extends AbstractSQLRewriter
{
    private const TEXT = ' text';
    private const BYTEA = ' bytea';
    private $stringReplacements = [
        ' tinytext'        => self::TEXT,
        ' mediumtext'    => self::TEXT,
        ' longtext'        => self::TEXT,
        ' blob'            => self::BYTEA,
        ' tinyblob'        => self::BYTEA,
        ' mediumblob'    => self::BYTEA,
        ' longblob'        => self::BYTEA,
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
        ' boolean'        => ' smallint',
        ' bool'            => ' smallint',
        ' json'            => ' jsonb',
        ' geometry'        => ' bytea',
        ' point'           => ' bytea',
        ' linestring'      => ' bytea',
        ' polygon'         => ' bytea',
        ' multipoint'      => ' bytea',
        ' multilinestring' => ' bytea',
        ' multipolygon'    => ' bytea',
        ' geometrycollection' => ' bytea',
    ];

    public function rewrite(): string
    {
        $sql = trim($this->original());
        if (preg_match(
            '/^CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(IF NOT EXISTS\s+)?([`"\']?[\w.]+[`"\']?)\s+LIKE\s+([`"\']?[\w.]+[`"\']?)\s*;?$/i',
            $sql,
            $likeMatch
        )) {
            $table = str_replace('.', '_', trim($likeMatch[2], '`"\''));
            $source = trim($likeMatch[3], '`"\'');
            return 'CREATE TABLE IF NOT EXISTS ' . $table . ' (LIKE ' . $source . ' INCLUDING ALL);';
        }

        // Normalize CREATE TABLE name and make all creates idempotent.
        $pattern = '/CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(IF NOT EXISTS\s+)?([`"\']?[\w.]+[`"\']?)\s*\(/i';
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
        $sql = preg_replace('/\s+DEFAULT\s+CHARSET\s*=\s*\w+/i', '', $sql);
        $sql = preg_replace('/\s+CHARSET\s*=\s*\w+/i', '', $sql);
        $sql = preg_replace('/\s+COLLATE\s*=\s*\w+/i', '', $sql);
        $sql = preg_replace('/\s+ROW_FORMAT\s*=\s*\w+/i', '', $sql);
        $sql = preg_replace('/\s+COMMENT\s*=\s*(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i', '', $sql);
        $sql = $this->stripTableOptions($sql);

        // Translate types and some other replacements
        $sql = str_ireplace(
            array_keys($this->stringReplacements),
            array_values($this->stringReplacements),
            $sql
        );

        $sql = preg_replace('/\bdouble\b(?!\s+precision)/i', 'double precision', $sql);
        $sql = preg_replace('/\s+CHARACTER SET\s+\w+/i', '', $sql);
        $sql = preg_replace('/\s+COLLATE\s+\w+/i', '', $sql);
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
        $pattern = '/,\s*(UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s+(`[^`]+`|"[^"]+"|\w+)?\s*\(((?:[^()]|\([^)]*\))*)\)/i';
        if (preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $kind = strtoupper(trim($match[1] ?? ''));
                if ($kind === 'FULLTEXT' || $kind === 'SPATIAL') {
                    continue;
                }
                $unique = $kind === 'UNIQUE' ? 'UNIQUE ' : '';
                $index = trim($match[2] ?? '', '`"');
                if ($index === '') {
                    $index = 'idx_' . substr(base_convert((string) crc32($match[3]), 10, 36), 0, 8);
                }
                $columns = $match[3];
                $columns = preg_replace(['/`/', '/"/', '/\(\d+\)/'], '', $columns);
                $indexName = $table . '_' . $index;
                $sql .= "\nCREATE {$unique}INDEX IF NOT EXISTS $indexName ON $table ($columns);";
            }
        }
        $sql = preg_replace($pattern, '', $sql);

        // Inline UNIQUE constraints that did not use the KEY word.
        $sql = preg_replace('/PRIMARY KEY\s+\w+\s*\((.*?)\)/i', 'PRIMARY KEY ($1)', $sql);

        // Remove constraint names that PostgreSQL does not need.
        $sql = preg_replace('/\bCONSTRAINT\s+`?\w+`?\s+(PRIMARY KEY|UNIQUE)\b/i', '$1', $sql);

        return $sql;
    }

    private function stripTableOptions(string $sql): string
    {
        $sql = rtrim($sql);
        $hasSemicolon = str_ends_with($sql, ';');
        if ($hasSemicolon) {
            $sql = rtrim(substr($sql, 0, -1));
        }
        $close = strrpos($sql, ')');
        if ($close === false) {
            return $sql . ($hasSemicolon ? ';' : '');
        }
        $tail = trim(substr($sql, $close + 1));
        if ($tail !== '' && preg_match('/^(?:AS\s+)?SELECT\b/i', $tail) === 1) {
            return $sql . ($hasSemicolon ? ';' : '');
        }
        return substr($sql, 0, $close + 1) . ($hasSemicolon ? ';' : '');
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
