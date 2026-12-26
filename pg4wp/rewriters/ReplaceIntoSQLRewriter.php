<?php

class ReplaceIntoSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = $this->original();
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
        $quotedStyle = strpos($statement, '`') !== false;
        $statement = str_replace('`', '"', $statement);

        $insertIndex = stripos($statement, 'REPLACE INTO');
        $valuesIndex = stripos($statement, 'VALUES');
        if ($insertIndex === false || $valuesIndex === false) {
            return $statement;
        }

        $tableAndColumns = trim(substr($statement, $insertIndex, $valuesIndex - $insertIndex));
        $columnsStartIndex = strpos($tableAndColumns, '(');
        $columnsEndIndex = strrpos($tableAndColumns, ')');
        if ($columnsStartIndex === false || $columnsEndIndex === false) {
            return $statement;
        }

        $tableSection = str_replace('REPLACE INTO', 'INSERT INTO', trim(substr($tableAndColumns, 0, $columnsStartIndex)));
        $columnsSection = trim(substr($tableAndColumns, $columnsStartIndex, $columnsEndIndex - $columnsStartIndex + 1));
        $valuesSection = trim(substr($statement, $valuesIndex));

        $updateCols = array_map(function ($col) {
            return trim($col, " \t\n\r\"");
        }, SQLRewriteUtils::splitTopLevel(substr($columnsSection, 1, -1), ','));

        $tableName = trim($tableSection);
        $tableName = preg_replace('/^INSERT\s+INTO\s+/i', '', $tableName);
        $tableName = trim($tableName, " \t\n\r\"");

        $primaryKey = $this->choosePrimaryKey($tableName, $updateCols);

        if (preg_match('/wc_admin_note_actions$/i', $tableName)) {
            // This table only has an auto-increment action_id. A REPLACE with no
            // conflicting unique key inserts a new row in MySQL.
            $postgresSQL = sprintf('%s %s %s', $tableSection, $columnsSection, $valuesSection);
        } else {
            $updateSection = $this->buildUpdateSection($updateCols, $primaryKey, $quotedStyle);
            $conflictKey = $quotedStyle ? '"' . $primaryKey . '"' : $primaryKey;
            $postgresSQL = sprintf(
                '%s %s %s ON CONFLICT (%s) DO UPDATE SET %s',
                $tableSection,
                $columnsSection,
                $valuesSection,
                $conflictKey,
                $updateSection
            );
        }

        return $this->appendReturning($postgresSQL);
    }

    private function choosePrimaryKey(string $tableName, array $updateCols): string
    {
        $primaryKey = $updateCols[0] ?? '';
        if (preg_match('/woocommerce_sessions$/i', $tableName)) {
            $primaryKey = 'session_key';
        } elseif (in_array('option_name', $updateCols, true)) {
            $primaryKey = 'option_name';
        } elseif (in_array('meta_name', $updateCols, true)) {
            $primaryKey = 'meta_name';
        } elseif (in_array('meta_key', $updateCols, true) && preg_match('/sitemeta$/i', $tableName)) {
            $primaryKey = 'meta_key';
        }
        return $primaryKey;
    }

    private function buildUpdateSection(array $updateCols, string $primaryKey, bool $quotedStyle): string
    {
        $quote = function (string $col) use ($quotedStyle): string {
            return $quotedStyle ? '"' . $col . '"' : $col;
        };
        $parts = [];
        foreach ($updateCols as $col) {
            if ($col !== $primaryKey) {
                $parts[] = $quote($col) . ' = EXCLUDED.' . $quote($col);
            }
        }
        if (empty($parts)) {
            $parts[] = $quote($primaryKey) . ' = EXCLUDED.' . $quote($primaryKey);
        }

        return implode(', ', $parts);
    }

    private function appendReturning(string $postgresSQL): string
    {
        if (false !== stripos($postgresSQL, 'RETURNING')) {
            return $postgresSQL;
        }

        $endOfStatement = $this->findSemicolon($postgresSQL);
        if ($endOfStatement === false) {
            return $postgresSQL . ' RETURNING *';
        }

        return substr($postgresSQL, 0, $endOfStatement) . ' RETURNING *' . substr($postgresSQL, $endOfStatement);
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
