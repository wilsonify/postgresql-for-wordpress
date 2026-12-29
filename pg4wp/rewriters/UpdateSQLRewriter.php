<?php

class UpdateSQLRewriter extends AbstractSQLRewriter
{
    private const CLAUSES = ['WHERE', 'ORDER BY', 'LIMIT'];

    public function rewrite(): string
    {
        $sql = trim($this->original());
        $sql = preg_replace('/^\s*UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*/i', 'UPDATE ', $sql);
        $sql = SQLRewriteFunctions::rewriteScalarFunctions($sql);
        $sql = SQLRewriteUtils::rewriteCastTypes($sql);
        $sql = $this->rewriteUpdate($sql);
        $sql = $this->normalizeOptionNull($sql);
        return str_replace("'0000-00-00 00:00:00'", "now() AT TIME ZONE 'gmt'", $sql);
    }

    private function rewriteUpdate(string $sql): string
    {
        $setPos = SQLRewriteUtils::findTopLevelKeywordPosition($sql, 'SET', 6);
        if ($setPos === null) {
            return $sql;
        }
        $targetPart = trim(substr($sql, 6, $setPos - 6));
        $rest = substr($sql, $setPos + 3);
        $clauses = $this->splitClauses($rest);
        $setSection = $this->stripTrailingSemicolon($clauses['set']);
        $trailingSemicolon = $this->hasTrailingSemicolon($clauses['set']) ? ';' : '';
        $where = $clauses['where'];
        $order = $clauses['order'];
        $limit = $this->parseLimit($clauses['limit']);

        [$targetTable, $targetAlias, $joins] = $this->parseTarget($targetPart);
        if ($targetTable === '') {
            return $sql;
        }
        $setSection = SQLRewriteSchema::convertByteaLiteralsInAssignments($targetTable, $setSection, $targetAlias);
        $setSection = $this->stripTargetQualifiers($setSection, $targetTable, $targetAlias);

        if (empty($joins)) {
            return $this->buildSingleTableUpdate(
                $targetTable,
                $targetAlias,
                $setSection,
                $where,
                $order,
                $limit,
                $trailingSemicolon
            );
        }

        $fromParts = [];
        $conditions = [];
        foreach ($joins as $join) {
            $fromParts[] = $join['table'] . ($join['alias'] !== null ? ' AS ' . $join['alias'] : '');
            if ($join['condition'] !== null && trim($join['condition']) !== '') {
                $conditions[] = '(' . trim($join['condition']) . ')';
            }
        }
        if ($where !== null && trim($where) !== '') {
            $conditions[] = '(' . trim($where) . ')';
        }
        $whereSql = empty($conditions) ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $targetDecl = $this->tableDeclaration($targetTable, $targetAlias);
        if ($limit !== null || $order !== null) {
            $subWhere = empty($conditions) ? '' : ' WHERE ' . implode(' AND ', $conditions);
            $sub = 'SELECT ctid FROM ' . $targetDecl . ', ' . implode(', ', $fromParts) . $subWhere;
            if ($order !== null && trim($order) !== '') {
                $sub .= ' ORDER BY ' . trim($order);
            }
            if ($limit !== null) {
                $sub .= ' LIMIT ' . $limit['limit'] . ($limit['offset'] > 0 ? ' OFFSET ' . $limit['offset'] : '');
            }
            return 'UPDATE ' . $targetDecl . ' SET ' . $setSection . ' WHERE ctid IN (' . $sub . ')' . $trailingSemicolon;
        }
        return 'UPDATE ' . $targetDecl . ' SET ' . $setSection . ' FROM ' . implode(', ', $fromParts)
            . $whereSql . $trailingSemicolon;
    }

    /**
     * @return array{set:string,where:?string,order:?string,limit:?string}
     */
    private function splitClauses(string $rest): array
    {
        $positions = [];
        foreach (self::CLAUSES as $clause) {
            $pos = SQLRewriteUtils::findTopLevelKeywordPosition($rest, $clause, 0);
            if ($pos !== null) {
                $positions[$clause] = $pos;
            }
        }
        asort($positions);
        $result = ['set' => trim($rest), 'where' => null, 'order' => null, 'limit' => null];
        $first = null;
        foreach ($positions as $clause => $pos) {
            $first = $pos;
            break;
        }
        if ($first === null) {
            return $result;
        }
        $result['set'] = trim(substr($rest, 0, $first));
        $keys = array_keys($positions);
        foreach ($keys as $index => $clause) {
            $start = $positions[$clause] + strlen($clause);
            $end = isset($keys[$index + 1]) ? $positions[$keys[$index + 1]] : strlen($rest);
            $value = rtrim(trim(substr($rest, $start, $end - $start)), "; \t\n\r");
            if (strtolower($clause) === 'where') {
                $result['where'] = $value;
            } elseif (strtolower($clause) === 'limit') {
                $result['limit'] = $value;
            } else {
                $result['order'] = $value;
            }
        }
        return $result;
    }

    /**
     * @return array{0:string,1:?string,2:array<int,array{table:string,alias:?string,condition:?string}>}
     */
    private function parseTarget(string $targetPart): array
    {
        $joinPattern = '\b(?:(?:LEFT|RIGHT|INNER|CROSS|OUTER|STRAIGHT_JOIN)\s+)?(?:OUTER\s+)?JOIN\b';
        $joinPositions = [];
        $offset = 0;
        while (($found = SQLRewriteUtils::findTopLevelPatternPosition($targetPart, $joinPattern, $offset)) !== null) {
            $joinPositions[] = $found;
            $offset = $found[0] + $found[1];
        }
        if (empty($joinPositions)) {
            return $this->parseCommaTarget($targetPart);
        }
        $firstJoin = $joinPositions[0][0];
        $targetDecl = trim(substr($targetPart, 0, $firstJoin));
        [$targetTable, $targetAlias] = $this->parseTableDeclaration($targetDecl);
        $joins = [];
        foreach ($joinPositions as $index => $found) {
            $start = $found[0];
            $end = isset($joinPositions[$index + 1]) ? $joinPositions[$index + 1][0] : strlen($targetPart);
            $segment = substr($targetPart, $start, $end - $start);
            $onPos = SQLRewriteUtils::findTopLevelKeywordPosition($segment, 'ON', 0);
            $condition = null;
            $tablePart = trim($segment);
            if ($onPos !== null) {
                $condition = trim(substr($segment, $onPos + 2));
                $tablePart = trim(substr($segment, 0, $onPos));
            }
            $tablePart = preg_replace(
                '/^(?:(?:LEFT|RIGHT|INNER|CROSS|OUTER|STRAIGHT_JOIN)\s+)?(?:OUTER\s+)?JOIN\s+/i',
                '',
                $tablePart
            );
            [$table, $alias] = $this->parseTableDeclaration(trim($tablePart));
            if ($table !== '') {
                $joins[] = ['table' => $table, 'alias' => $alias, 'condition' => $condition];
            }
        }
        return [$targetTable, $targetAlias, $joins];
    }

    /**
     * @return array{0:string,1:?string,2:array<int,array{table:string,alias:?string,condition:?string}>}
     */
    private function parseCommaTarget(string $targetPart): array
    {
        $parts = SQLRewriteUtils::splitTopLevel($targetPart, ',');
        [$targetTable, $targetAlias] = $this->parseTableDeclaration(trim($parts[0] ?? ''));
        $joins = [];
        foreach (array_slice($parts, 1) as $part) {
            [$table, $alias] = $this->parseTableDeclaration(trim($part));
            if ($table !== '') {
                $joins[] = ['table' => $table, 'alias' => $alias, 'condition' => null];
            }
        }
        return [$targetTable, $targetAlias, $joins];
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
        if ($alias !== null && in_array(strtoupper($alias), ['SET', 'WHERE', 'ORDER', 'LIMIT'], true)) {
            $alias = null;
        }
        return [$table, $alias];
    }

    private function stripTargetQualifiers(string $setSection, string $table, ?string $alias): string
    {
        $parts = [];
        foreach (SQLRewriteUtils::splitTopLevel($setSection, ',') as $assignment) {
            $assignment = trim($assignment);
            if ($assignment === '') {
                continue;
            }
            $assignmentParts = SQLRewriteUtils::splitTopLevelKeyword($assignment, '=');
            if (count($assignmentParts) !== 2) {
                $parts[] = $assignment;
                continue;
            }
            $left = trim($assignmentParts[0]);
            foreach ([$alias, $table] as $qualifier) {
                if ($qualifier !== null && $qualifier !== '' && stripos($left, $qualifier . '.') === 0) {
                    $left = substr($left, strlen($qualifier) + 1);
                    break;
                }
            }
            $parts[] = $left . ' = ' . trim($assignmentParts[1]);
        }
        return implode(', ', $parts);
    }

    /**
     * @param array{limit:int,offset:int}|null $limit
     */
    private function buildSingleTableUpdate(
        string $table,
        ?string $alias,
        string $setSection,
        ?string $where,
        ?string $order,
        ?array $limit,
        string $trailingSemicolon
    ): string {
        $targetDecl = $this->tableDeclaration($table, $alias);
        if ($limit === null) {
            return 'UPDATE ' . $targetDecl . ' SET ' . $setSection
                . ($where !== null && trim($where) !== '' ? ' WHERE ' . trim($where) : '')
                . $trailingSemicolon;
        }
        $sub = 'SELECT ctid FROM ' . $targetDecl
            . ($where !== null && trim($where) !== '' ? ' WHERE ' . trim($where) : '')
            . ($order !== null && trim($order) !== '' ? ' ORDER BY ' . trim($order) : '')
            . ' LIMIT ' . $limit['limit']
            . ($limit['offset'] > 0 ? ' OFFSET ' . $limit['offset'] : '');
        return 'UPDATE ' . $targetDecl . ' SET ' . $setSection . ' WHERE ctid IN (' . $sub . ')' . $trailingSemicolon;
    }

    /**
     * @return array{limit:int,offset:int}|null
     */
    private function parseLimit(?string $limit): ?array
    {
        if ($limit === null || trim($limit) === '') {
            return null;
        }
        $limit = trim($limit, " \t\n\r;");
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

    private function tableDeclaration(string $table, ?string $alias): string
    {
        return $table . ($alias !== null ? ' AS ' . $alias : '');
    }

    private function hasTrailingSemicolon(string $section): bool
    {
        return preg_match('/;\s*$/', $section) === 1;
    }

    private function stripTrailingSemicolon(string $section): string
    {
        return rtrim(preg_replace('/;\s*$/', '', $section));
    }

    private function normalizeOptionNull(string $sql): string
    {
        global $wpdb;
        $options = (isset($wpdb) && is_object($wpdb) && !empty($wpdb->options)) ? $wpdb->options : null;
        if ($options === null) {
            return $sql;
        }
        $pattern = '/UPDATE\s+`?"?' . preg_quote($options, '/') . '`?"?\s+SET\s+`?"?option_value`?"?\s*=\s*NULL\s+WHERE\s+`?"?option_name`?"?\s*=\s*\'(.+)\'/i';
        return preg_replace($pattern, "UPDATE $options SET option_value = '' WHERE option_name = '$1'", $sql);
    }
}
