<?php

class ReplaceIntoSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $convertedStatements = [];
        foreach (SQLRewriteUtils::splitTopLevel($this->original(), ';') as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            $convertedStatements[] = $this->convertStatement($statement);
        }
        return implode('; ', $convertedStatements);
    }

    private function convertStatement(string $statement): string
    {
        $statement = preg_replace('/^\s*REPLACE\s+(?:(?:LOW_PRIORITY|DELAYED)\s+)*INTO\b/i', 'INSERT INTO', $statement, 1);
        $statement = SQLRewriteFunctions::rewriteScalarFunctions($statement);
        $statement = SQLRewriteUtils::rewriteCastTypes($statement);

        if (!preg_match('/^\s*INSERT\s+INTO\s+([`"\w.]+)\s*(?:\(([^)]*)\))?\s*(VALUES\b.*)$/is', $statement, $m)) {
            return $statement;
        }
        $tableToken = strpos($m[1], '`') !== false ? '"' . trim($m[1], '`"') . '"' : $m[1];
        $tableSection = 'INSERT INTO ' . $tableToken;
        $tableName = trim($m[1], "`\"'");
        $forceQuote = strpos($m[0], '`') !== false;
        $columns = [];
        if ($m[2] !== '') {
            foreach (SQLRewriteUtils::splitTopLevel($m[2], ',') as $column) {
                $name = trim($column, " \t\n\r`\"");
                if ($name !== '') {
                    $columns[] = $name;
                }
            }
        }
        $columnsSection = '(' . implode(', ', array_map(
            static fn (string $column): string => SQLRewriteUtils::formatIdentifier($column, $forceQuote),
            $columns
        )) . ')';
        $valuesSection = trim($m[3]);
        $valuesSection = SQLRewriteSchema::convertByteaLiteralsInValues($tableName, $columns, $valuesSection);

        $trailing = '';
        if (preg_match('/;\s*$/', $valuesSection) === 1) {
            $valuesSection = rtrim(substr($valuesSection, 0, -1));
        }

        $primaryKey = SQLRewriteSchema::resolveConflictColumns($tableName, $columns, []);
        if (empty($primaryKey)) {
            $postgresSQL = $tableSection . ' ' . $columnsSection . ' ' . $valuesSection;
        } else {
            $updateSection = $this->buildUpdateSection($columns, $primaryKey, $forceQuote);
            $conflictKey = implode(', ', array_map(
                static fn (string $column): string => SQLRewriteUtils::formatIdentifier($column, $forceQuote),
                $primaryKey
            ));
            $postgresSQL = $tableSection . ' ' . $columnsSection . ' ' . $valuesSection
                . ' ON CONFLICT (' . $conflictKey . ') DO UPDATE SET ' . $updateSection;
        }

        if (false === stripos($postgresSQL, 'RETURNING')) {
            $postgresSQL .= ' RETURNING *';
        }
        return $postgresSQL . $trailing;
    }

    /**
     * @param string[] $updateCols
     * @param string[] $primaryKey
     */
    private function buildUpdateSection(array $updateCols, array $primaryKey, bool $forceQuote): string
    {
        $primaryLower = array_map('strtolower', $primaryKey);
        $parts = [];
        foreach ($updateCols as $col) {
            if (!in_array(strtolower($col), $primaryLower, true)) {
                $identifier = SQLRewriteUtils::formatIdentifier($col, $forceQuote);
                $parts[] = $identifier . ' = EXCLUDED.' . $identifier;
            }
        }
        if (empty($parts)) {
            $first = $updateCols[0] ?? $primaryKey[0];
            $identifier = SQLRewriteUtils::formatIdentifier($first, $forceQuote);
            $parts[] = $identifier . ' = EXCLUDED.' . $identifier;
        }
        return implode(', ', $parts);
    }
}
