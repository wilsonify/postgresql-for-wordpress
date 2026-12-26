<?php

class InsertSQLRewriter extends AbstractSQLRewriter
{
    private const ON_DUPLICATE_KEY = 'ON DUPLICATE KEY UPDATE';

    public function rewrite(): string
    {
        global $wpdb;

        $sql = $this->original();

        // MySQL allows INSERT without INTO (Action Scheduler uses it for logs).
        if (preg_match('/^(\s*INSERT)\s+(.*)$/is', $sql, $im)) {
            $rest = $im[2];
            if (!preg_match('/^(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*INTO\b/i', $rest)
                && preg_match('/^((?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*)(.*)$/is', $rest, $rm)) {
                $rest = $rm[1] . 'INTO ' . $rm[2];
            }
            $sql = $im[1] . ' ' . $rest;
        }

        // MySQL INSERT ... SET col = value, ... -> INSERT ... (cols) VALUES (...).
        if (preg_match('/^(\s*INSERT\s+(?:IGNORE\s+)?INTO\s+`?[a-zA-Z0-9_]+`?)\s+SET\s+(.+)$/is', $sql, $m)) {
            $assignments = SQLRewriteUtils::splitTopLevel($m[2], ',');
            $cols = [];
            $vals = [];
            foreach ($assignments as $assignment) {
                $parts = SQLRewriteUtils::splitTopLevelKeyword($assignment, '=');
                if (count($parts) !== 2) {
                    // Fallback for assignments without spaces around "=".
                    $parts = explode('=', $assignment, 2);
                }
                if (count($parts) !== 2) {
                    continue;
                }
                $cols[] = trim($parts[0]);
                $vals[] = trim($parts[1]);
            }
            if (!empty($cols)) {
                $sql = $m[1] . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
            }
        }

        // Those are used when we need to set the date to now() in gmt time
        $sql = str_replace("'0000-00-00 00:00:00'", 'now() AT TIME ZONE \'gmt\'', $sql);
        $sql = str_replace('utc_timestamp()', "CURRENT_TIMESTAMP AT TIME ZONE 'UTC'", $sql);

        // Multiple values group when calling INSERT INTO don't always work
        if (isset($wpdb->options) && false !== strpos($sql, $wpdb->options) && false !== strpos($sql, '), (')) {
            $sql = $this->splitMultipleValues($sql);
        }

        // Swap ON DUPLICATE KEY SYNTAX. Handle IGNORE separately.
        if (false !== stripos($sql, self::ON_DUPLICATE_KEY)) {
            $sql = $this->rewriteOnDuplicateKey($sql);
        } elseif (preg_match('/^\s*INSERT\s+IGNORE\b/i', $sql)) {
            $sql = preg_replace('/^\s*INSERT\s+IGNORE\b/i', 'INSERT', $sql, 1);
            $sql = $this->insertBeforeReturningOrEnd($sql, ' ON CONFLICT DO NOTHING');
        }

        // To avoid Encoding errors when inserting data coming from outside
        if (preg_match('/^./us', $sql, $ar) != 1) {
            $sql = utf8_encode($sql);
        }

        return $this->appendReturning($sql);
    }

    private function insertBeforeReturningOrEnd(string $sql, string $clause): string
    {
        $endOfStatement = $this->findSemicolon($sql);
        if ($endOfStatement === false) {
            return rtrim($sql) . $clause;
        }
        return substr($sql, 0, $endOfStatement) . $clause . substr($sql, $endOfStatement);
    }

    private function splitMultipleValues(string $sql): string
    {
        $pattern = '/INSERT INTO.+?VALUES/i';
        preg_match($pattern, $sql, $matches);
        if (!isset($matches[0])) {
            return $sql;
        }
        $insert = $matches[0];

        return str_replace('), (', ');' . $insert . '(', $sql);
    }

    private function rewriteOnDuplicateKey(string $sql): string
    {
        $convertedStatements = [];

        foreach ($this->splitStatements($sql) as $statement) {
            $statement = trim($statement);

            if (empty($statement)) {
                continue;
            }

            $convertedStatements[] = $this->convertStatement($statement);
        }

        return implode('; ', $convertedStatements);
    }

    private function convertStatement(string $statement): string
    {
        $statement = str_replace('`', '"', $statement);

        $insertIndex = stripos($statement, 'INSERT INTO');
        $valuesIndex = stripos($statement, 'VALUES');
        $onDuplicateKeyIndex = stripos($statement, self::ON_DUPLICATE_KEY);
        if ($insertIndex === false || $valuesIndex === false || $onDuplicateKeyIndex === false) {
            return $statement;
        }

        $tableSection = trim(substr($statement, $insertIndex, $valuesIndex - $insertIndex));
        $valuesSection = trim(substr($statement, $valuesIndex, $onDuplicateKeyIndex - $valuesIndex));
        $updateSection = trim(substr($statement, $onDuplicateKeyIndex + strlen(self::ON_DUPLICATE_KEY)));

        $updateCols = [];
        $assignments = [];
        foreach (SQLRewriteUtils::splitTopLevel($updateSection, ',') as $assignment) {
            $assignment = trim($assignment);
            if ($assignment === '') {
                continue;
            }
            $parts = SQLRewriteUtils::splitTopLevelKeyword($assignment, '=');
            if (count($parts) !== 2) {
                $parts = explode('=', $assignment, 2);
            }
            if (count($parts) !== 2) {
                continue;
            }
            $col = trim($parts[0], " \t\n\r\"");
            $rhs = trim($parts[1]);
            // MySQL VALUES(col) refers to the value proposed for insertion.
            $rhs = preg_replace('/\bVALUES\s*\(\s*"?([a-zA-Z0-9_]+)"?\s*\)/i', 'EXCLUDED."$1"', $rhs);
            if (preg_match('/^EXCLUDED\."?([a-zA-Z0-9_]+)"?$/', $rhs, $m)) {
                $rhs = 'EXCLUDED."' . $m[1] . '"';
            }
            $updateCols[] = $col;
            $assignments[] = '"' . $col . '" = ' . $rhs;
        }

        $primaryKey = $this->choosePrimaryKey($tableSection, $updateCols);

        return sprintf(
            '%s %s ON CONFLICT ("%s") DO UPDATE SET %s',
            $tableSection,
            $valuesSection,
            $primaryKey,
            implode(', ', $assignments)
        );
    }

    private function choosePrimaryKey(string $tableSection, array $updateCols): string
    {
        if (preg_match('/woocommerce_sessions/i', $tableSection)) {
            return 'session_key';
        }

        if (in_array('option_name', $updateCols, true)) {
            return 'option_name';
        }

        if (in_array('meta_name', $updateCols, true)) {
            return 'meta_name';
        }

        // WordPress/WooCommerce tables with well-known unique keys.
        if (preg_match('/wp_options\b/i', $tableSection)) {
            return 'option_name';
        }
        if (preg_match('/wp_sitemeta\b/i', $tableSection)) {
            return 'meta_key';
        }
        if (preg_match('/wp_termmeta\b/i', $tableSection)) {
            return 'meta_id';
        }
        if (preg_match('/wp_postmeta\b/i', $tableSection)) {
            return 'meta_id';
        }
        if (preg_match('/wp_usermeta\b/i', $tableSection)) {
            return 'umeta_id';
        }
        if (preg_match('/wp_commentmeta\b/i', $tableSection)) {
            return 'meta_id';
        }

        return $updateCols[0] ?? '';
    }

    private function appendReturning(string $sql): string
    {
        if (false !== stripos($sql, 'RETURNING')) {
            return $sql;
        }

        $endOfStatement = $this->findSemicolon($sql);
        if ($endOfStatement === false) {
            return $sql . ' RETURNING *';
        }

        return substr($sql, 0, $endOfStatement) . ' RETURNING *' . substr($sql, $endOfStatement);
    }

    private function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $quote = null;

        for ($i = 0, $len = strlen($sql); $i < $len; $i++) {
            $char = $sql[$i];

            if ($quote) {
                if ($char === $quote && $sql[$i - 1] !== '\\') {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === ';') {
                $statements[] = $buffer . ';';
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        if (!empty($buffer)) {
            $statements[] = $buffer;
        }

        return $statements;
    }

    private function findSemicolon($sql)
    {
        $quoteOpened = false;
        $parenthesisDepth = 0;

        $sqlAsArray = str_split($sql);
        for ($i = 0; $i < count($sqlAsArray); $i++) {
            if (($sqlAsArray[$i] == '"' || $sqlAsArray[$i] == "'") && ($i == 0 || $sqlAsArray[$i - 1] != '\\')) {
                $quoteOpened = !$quoteOpened;
            } elseif ($sqlAsArray[$i] == '(' && !$quoteOpened) {
                $parenthesisDepth++;
            } elseif ($sqlAsArray[$i] == ')' && !$quoteOpened) {
                $parenthesisDepth--;
            } elseif ($sqlAsArray[$i] == ';' && !$quoteOpened && $parenthesisDepth == 0) {
                return $i;
            }
        }

        return false;
    }
}
