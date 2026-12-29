<?php

class InsertSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $ignore = false;
        $sql = $this->stripInsertModifiers($this->original(), $ignore);
        $sql = $this->addIntoKeyword($sql);
        $sql = $this->rewriteInsertSet($sql);

        // Those are used when we need to set the date to now() in gmt time
        $sql = str_replace("'0000-00-00 00:00:00'", "now() AT TIME ZONE 'gmt'", $sql);
        $sql = str_replace('utc_timestamp()', "CURRENT_TIMESTAMP AT TIME ZONE 'UTC'", $sql);
        $sql = SQLRewriteFunctions::rewriteScalarFunctions($sql);
        $sql = SQLRewriteUtils::rewriteCastTypes($sql);
        $sql = $this->rewriteByteaValues($sql);

        $duplicate = SQLRewriteUtils::findTopLevelPatternPosition($sql, '\bON\s+DUPLICATE\s+KEY\s+UPDATE\b');
        if ($duplicate !== null) {
            $sql = $this->rewriteOnDuplicateKey($sql, $duplicate);
        } elseif ($ignore) {
            $sql = $this->insertBeforeEnd($sql, ' ON CONFLICT DO NOTHING');
        }

        return $this->appendReturning($sql);
    }

    private function stripInsertModifiers(string $sql, bool &$ignore): string
    {
        $sql = ltrim($sql);
        if (!preg_match('/^INSERT\s+((?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*)/i', $sql, $m)) {
            return $sql;
        }
        $ignore = preg_match('/\bIGNORE\b/i', $m[1]) === 1;
        return 'INSERT ' . ltrim(substr($sql, strlen($m[0])));
    }

    private function addIntoKeyword(string $sql): string
    {
        // MySQL allows INSERT without INTO (Action Scheduler uses it for logs).
        if (preg_match('/^(\s*INSERT)\s+(.*)$/is', $sql, $im)) {
            $rest = $im[2];
            if (!preg_match('/^(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*INTO\b/i', $rest)
                && preg_match('/^((?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*)(.*)$/is', $rest, $rm)) {
                $rest = $rm[1] . 'INTO ' . $rm[2];
            }
            $sql = $im[1] . ' ' . $rest;
        }
        return $sql;
    }

    private function rewriteInsertSet(string $sql): string
    {
        // MySQL INSERT ... SET col = value, ... -> INSERT ... (cols) VALUES (...).
        if (!preg_match('/^(\s*INSERT\s+INTO\s+[`"\w.]+)\s+SET\s+(.+)$/is', $sql, $m)) {
            return $sql;
        }
        $assignments = SQLRewriteUtils::splitTopLevel($m[2], ',');
        $cols = [];
        $vals = [];
        foreach ($assignments as $assignment) {
            $parts = SQLRewriteUtils::splitTopLevelKeyword($assignment, '=');
            if (count($parts) !== 2) {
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
        return $sql;
    }

    /**
     * @return array{INSERT:[0],1}
     */
    private function parseInsertHeader(string $sql): ?array
    {
        if (!preg_match('/^\s*INSERT\s+INTO\s+([`"\w.]+)\s*(?:\(([^)]*)\))?/i', $sql, $m)) {
            return null;
        }
        $table = trim($m[1], "`\"'");
        $columns = [];
        if (isset($m[2]) && $m[2] !== '') {
            foreach (SQLRewriteUtils::splitTopLevel($m[2], ',') as $column) {
                $name = trim($column, " \t\n\r`\"");
                if ($name !== '') {
                    $columns[] = $name;
                }
            }
        }
        return ['table' => $table, 'columns' => $columns, 'header_end' => strlen($m[0]), 'raw' => $m[0]];
    }

    private function rewriteByteaValues(string $sql): string
    {
        $header = $this->parseInsertHeader($sql);
        if ($header === null) {
            return $sql;
        }
        $valuesPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'VALUES', $header['header_end']);
        if ($valuesPos === null) {
            return $sql;
        }
        $end = SQLRewriteUtils::findTopLevelPatternPosition($sql, '\bON\s+DUPLICATE\s+KEY\s+UPDATE\b', $valuesPos);
        $endPos = $end !== null ? $end[0] : strlen($sql);
        $valuesSql = substr($sql, $valuesPos, $endPos - $valuesPos);
        $converted = SQLRewriteSchema::convertByteaLiteralsInValues($header['table'], $header['columns'], $valuesSql);
        if ($converted === $valuesSql) {
            return $sql;
        }
        return substr($sql, 0, $valuesPos) . $converted . substr($sql, $endPos);
    }

    /**
     * @param array{0:int,1:int} $duplicate
     */
    private function rewriteOnDuplicateKey(string $sql, array $duplicate): string
    {
        $before = substr($sql, 0, $duplicate[0]);
        $after = substr($sql, $duplicate[0] + $duplicate[1]);
        $trailing = '';
        if (preg_match('/;\s*$/', $after, $tm)) {
            $trailing = $tm[0];
            $after = substr($after, 0, strlen($after) - strlen($tm[0]));
        }
        $header = $this->parseInsertHeader($before);
        if ($header === null) {
            return $sql;
        }
        $forceQuote = strpos($header['raw'], '`') !== false;
        if ($forceQuote) {
            $before = SQLRewriteUtils::convertBackticksToQuotes($before);
        }
        $updateParts = $this->parseUpdateAssignments($after, $forceQuote);
        if (empty($updateParts['cols']) && trim($after) !== '') {
            return $sql;
        }
        $target = SQLRewriteSchema::resolveConflictColumns(
            $header['table'],
            $header['columns'],
            $updateParts['cols']
        );
        if (empty($target)) {
            return rtrim($before) . $trailing;
        }
        $targetSql = [];
        foreach ($target as $column) {
            $targetSql[] = SQLRewriteUtils::formatIdentifier($column, $forceQuote);
        }
        $separator = substr($before, strlen(rtrim($before)));
        if ($separator === '') {
            $separator = ' ';
        }
        return rtrim($before) . $separator . 'ON CONFLICT (' . implode(', ', $targetSql) . ') DO UPDATE SET '
            . implode(', ', $updateParts['assignments']) . $trailing;
    }

    /**
     * @return array{cols:string[],assignments:string[]}
     */
    private function parseUpdateAssignments(string $updateSection, bool $forceQuote): array
    {
        $cols = [];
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
            $col = trim($parts[0], " \t\n\r\"`");
            $col = preg_replace('/^.*\./', '', $col);
            $rhs = trim($parts[1]);
            $rhs = SQLRewriteUtils::replaceValuesReferences($rhs, $forceQuote);
            $cols[] = $col;
            $assignments[] = SQLRewriteUtils::formatIdentifier($col, $forceQuote) . ' = ' . $rhs;
        }
        return ['cols' => $cols, 'assignments' => $assignments];
    }

    private function insertBeforeEnd(string $sql, string $clause): string
    {
        $endOfStatement = $this->findSemicolon($sql);
        if ($endOfStatement === false) {
            return rtrim($sql) . $clause;
        }
        return rtrim(substr($sql, 0, $endOfStatement)) . $clause . substr($sql, $endOfStatement);
    }

    private function appendReturning(string $sql): string
    {
        if (false !== stripos($sql, 'RETURNING')) {
            return $sql;
        }
        return $this->insertBeforeEnd($sql, ' RETURNING *');
    }

    private function findSemicolon(string $sql)
    {
        $parts = SQLRewriteUtils::splitTopLevel($sql, ';');
        if (count($parts) > 1) {
            return strlen($parts[0]);
        }
        return false;
    }
}
