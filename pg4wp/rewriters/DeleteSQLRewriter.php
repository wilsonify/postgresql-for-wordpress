<?php

class DeleteSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());
        $sql = preg_replace(
            '/^\s*DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*/i',
            'DELETE ',
            $sql
        );
        $sql = SQLRewriteFunctions::rewriteScalarFunctions($sql);
        $sql = SQLRewriteUtils::rewriteCastTypes($sql);
        return $this->rewriteDelete($sql);
    }

    private function rewriteDelete(string $sql): string
    {
        if (!preg_match('/^DELETE\s+/i', $sql)) {
            return $sql;
        }
        $fromPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'FROM', 6);
        if ($fromPos === null) {
            return $sql;
        }
        $targets = trim(substr($sql, 6, $fromPos - 6));
        $afterFrom = substr($sql, $fromPos + 4);
        $clauses = $this->splitClauses($afterFrom);
        $fromSection = trim($clauses['from']);
        $fromSection = rtrim($fromSection, "; \t\n\r");

        if ($targets === '' || $this->isSimpleFrom($fromSection)) {
            return $this->rewriteSimpleDelete($fromSection, $clauses);
        }
        return $this->rewriteMultiTableDelete($targets, $fromSection, $clauses);
    }

    private function isSimpleFrom(string $fromSection): bool
    {
        if (SQLRewriteUtils::findTopLevelKeywordPosition($fromSection, 'JOIN', 0) !== null) {
            return false;
        }
        return count(SQLRewriteUtils::splitTopLevel($fromSection, ',')) === 1;
    }

    /**
     * @return array{from:string,where:?string,order:?string,limit:?string}
     */
    private function splitClauses(string $afterFrom): array
    {
        $positions = [];
        foreach (['WHERE', 'ORDER BY', 'LIMIT'] as $clause) {
            $pos = SQLRewriteUtils::findTopLevelKeywordPosition($afterFrom, $clause, 0);
            if ($pos !== null) {
                $positions[$clause] = $pos;
            }
        }
        asort($positions);
        $result = ['from' => trim($afterFrom), 'where' => null, 'order' => null, 'limit' => null];
        $first = null;
        foreach ($positions as $pos) {
            $first = $pos;
            break;
        }
        if ($first === null) {
            return $result;
        }
        $result['from'] = trim(substr($afterFrom, 0, $first));
        $keys = array_keys($positions);
        foreach ($keys as $index => $clause) {
            $start = $positions[$clause] + strlen($clause);
            $end = isset($keys[$index + 1]) ? $positions[$keys[$index + 1]] : strlen($afterFrom);
            $value = rtrim(trim(substr($afterFrom, $start, $end - $start)), ';');
            if ($clause === 'WHERE') {
                $result['where'] = $value;
            } elseif ($clause === 'LIMIT') {
                $result['limit'] = $value;
            } else {
                $result['order'] = $value;
            }
        }
        return $result;
    }

    /**
     * @param array{from:string,where:?string,order:?string,limit:?string} $clauses
     */
    private function rewriteSimpleDelete(string $fromSection, array $clauses): string
    {
        $where = $clauses['where'];
        $order = $clauses['order'];
        $limit = $this->parseLimit($clauses['limit']);
        if ($limit === null) {
            return 'DELETE FROM ' . $fromSection
                . ($where !== null && trim($where) !== '' ? ' WHERE ' . trim($where) : '');
        }
        $sub = 'SELECT ctid FROM ' . $fromSection
            . ($where !== null && trim($where) !== '' ? ' WHERE ' . trim($where) : '')
            . ($order !== null && trim($order) !== '' ? ' ORDER BY ' . trim($order) : '')
            . ' LIMIT ' . $limit['limit']
            . ($limit['offset'] > 0 ? ' OFFSET ' . $limit['offset'] : '');
        return 'DELETE FROM ' . $fromSection . ' WHERE ctid IN (' . $sub . ')';
    }

    private function rewriteMultiTableDelete(string $targets, string $fromSection, array $clauses): string
    {
        $deleteTarget = trim(SQLRewriteUtils::splitTopLevel($targets, ',')[0], "`\"' ");
        if (strpos($deleteTarget, '.') !== false) {
            $deleteTarget = trim(substr($deleteTarget, strrpos($deleteTarget, '.') + 1), "`\"' ");
        }
        $parts = $this->parseFromParts($fromSection);
        $whereParts = [];
        if ($clauses['where'] !== null && trim($clauses['where']) !== '') {
            $whereParts[] = '(' . trim($clauses['where']) . ')';
        }
        foreach ($parts as $part) {
            if ($part['condition'] !== null && trim($part['condition']) !== '') {
                $whereParts[] = '(' . trim($part['condition']) . ')';
            }
        }
        $targetIndex = 0;
        foreach ($parts as $index => $part) {
            if ($part['alias'] !== null && strcasecmp($part['alias'], $deleteTarget) === 0) {
                $targetIndex = $index;
                break;
            }
            if ($part['table'] !== '' && strcasecmp($part['table'], $deleteTarget) === 0) {
                $targetIndex = $index;
                break;
            }
            if ($part['alias'] === null && strcasecmp($part['table'], $deleteTarget) === 0) {
                $targetIndex = $index;
                break;
            }
        }
        $target = $parts[$targetIndex] ?? ['table' => $deleteTarget, 'alias' => null, 'condition' => null];
        $deleteTable = $target['table'];
        $deleteAlias = $target['alias'];
        $usingDeclarations = [];
        foreach ($parts as $index => $part) {
            if ($index === $targetIndex) {
                continue;
            }
            $usingDeclarations[] = $part['declaration'];
        }
        $whereSql = empty($whereParts) ? '' : ' WHERE ' . implode(' AND ', $whereParts);
        $targetDecl = $deleteTable . ($deleteAlias !== null ? ' ' . $deleteAlias : '');
        if (empty($usingDeclarations)) {
            return 'DELETE FROM ' . $fromSection . $whereSql;
        }
        $usingSql = implode(', ', $usingDeclarations);
        $limit = $this->parseLimit($clauses['limit']);
        if ($limit !== null) {
            $sub = 'SELECT ' . ($deleteAlias !== null ? $deleteAlias . '.' : '') . 'ctid FROM ' . $fromSection
                . $whereSql
                . ($clauses['order'] !== null && trim($clauses['order']) !== '' ? ' ORDER BY ' . trim($clauses['order']) : '')
                . ' LIMIT ' . $limit['limit']
                . ($limit['offset'] > 0 ? ' OFFSET ' . $limit['offset'] : '');
            return 'DELETE FROM ' . $targetDecl . ' WHERE ctid IN (' . $sub . ')';
        }
        return 'DELETE FROM ' . $targetDecl . ' USING ' . $usingSql . $whereSql;
    }

    /**
     * @return array<int,array{table:string,alias:?string,condition:?string,declaration:string}>
     */
    private function parseFromParts(string $fromSection): array
    {
        $result = [];
        $offset = 0;
        $pattern = '\b(?:(?:LEFT|RIGHT|INNER|CROSS|OUTER|STRAIGHT_JOIN)\s+)?(?:OUTER\s+)?JOIN\b';
        $joins = [];
        while (($found = SQLRewriteUtils::findTopLevelPatternPosition($fromSection, $pattern, $offset)) !== null) {
            $joins[] = $found;
            $offset = $found[0] + $found[1];
        }
        if (empty($joins)) {
            foreach (SQLRewriteUtils::splitTopLevel($fromSection, ',') as $part) {
                $part = trim($part);
                [$table, $alias] = $this->parseTableDeclaration($part);
                if ($table !== '') {
                    $result[] = [
                        'table' => $table,
                        'alias' => $alias,
                        'condition' => null,
                        'declaration' => $table . ($alias !== null ? ' ' . $alias : ''),
                    ];
                }
            }
            return $result;
        }
        $primaryDecl = trim(substr($fromSection, 0, $joins[0][0]));
        [$primaryTable, $primaryAlias] = $this->parseTableDeclaration($primaryDecl);
        if ($primaryTable !== '') {
            $result[] = [
                'table' => $primaryTable,
                'alias' => $primaryAlias,
                'condition' => null,
                'declaration' => $primaryTable . ($primaryAlias !== null ? ' ' . $primaryAlias : ''),
            ];
        }
        foreach ($joins as $index => $found) {
            $start = $found[0];
            $end = isset($joins[$index + 1]) ? $joins[$index + 1][0] : strlen($fromSection);
            $segment = substr($fromSection, $start, $end - $start);
            $onPos = SQLRewriteUtils::findTopLevelKeywordPosition($segment, 'ON', 0);
            $condition = null;
            $tablePart = $segment;
            if ($onPos !== null) {
                $condition = trim(substr($segment, $onPos + 2));
                $tablePart = substr($segment, 0, $onPos);
            }
            $tablePart = preg_replace(
                '/^(?:(?:LEFT|RIGHT|INNER|CROSS|OUTER|STRAIGHT_JOIN)\s+)?(?:OUTER\s+)?JOIN\s+/i',
                '',
                trim($tablePart)
            );
            [$table, $alias] = $this->parseTableDeclaration(trim($tablePart));
            if ($table !== '') {
                $result[] = [
                    'table' => $table,
                    'alias' => $alias,
                    'condition' => $condition,
                    'declaration' => $table . ($alias !== null ? ' ' . $alias : ''),
                ];
            }
        }
        return $result;
    }

    /**
     * @return array{0:string,1:?string}
     */
    private function parseTableDeclaration(string $declaration): array
    {
        $declaration = trim($declaration);
        if ($declaration === '') {
            return ['', null];
        }
        if (!preg_match('/^([`"\w.]+)(?:\s+(?:AS\s+)?([`"\w]+))?$/i', $declaration, $m)) {
            return [trim($declaration, "`\"'"), null];
        }
        $table = trim($m[1], "`\"'");
        $alias = isset($m[2]) ? trim($m[2], "`\"'") : null;
        if ($alias !== null && in_array(strtoupper($alias), ['WHERE', 'ORDER', 'LIMIT', 'USING'], true)) {
            $alias = null;
        }
        return [$table, $alias];
    }

    /**
     * @return array{limit:int,offset:int}|null
     */
    private function parseLimit(?string $limit): ?array
    {
        if ($limit === null || trim($limit) === '') {
            return null;
        }
        $limit = rtrim(trim($limit), ';');
        if (preg_match('/^(\d+)\s*,\s*(\d+)$/', $limit, $m)) {
            return ['offset' => (int) $m[1], 'limit' => (int) $m[2]];
        }
        if (preg_match('/^(\d+)\s+OFFSET\s+(\d+)$/i', $limit, $m)) {
            return ['offset' => (int) $m[2], 'limit' => (int) $m[1]];
        }
        if (preg_match('/^(\d+)$/', $limit, $m)) {
            return ['offset' => 0, 'limit' => (int) $m[1]];
        }
        return null;
    }
}
