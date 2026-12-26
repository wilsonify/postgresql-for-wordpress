<?php

class DeleteSQLRewriter extends AbstractSQLRewriter
{
    private const WHERE = 'WHERE ';
    private const OR_CLAUSE = ') OR (';
    private const TRIMMABLE = " \t\n\r;";

    public function rewrite(): string
    {
        global $wpdb;

        $sql = $this->original();
        $prefix = $wpdb->prefix ?? 'wp_';

        $sql = $this->rewriteOptionsOrSitemeta($sql, $prefix)
            ?? $this->rewriteJoinDelete($sql)
            ?? $this->rewriteGeneralOrSingle($sql, $prefix);

        // Akismet sometimes doesn't write 'comment_ID' with 'ID' in capitals where needed ...
        if (isset($wpdb->comments) && false !== strpos($sql, $wpdb->comments)) {
            $sql = str_replace(' comment_id ', ' comment_ID ', $sql);
        }

        return $sql;
    }

    private function rewriteOptionsOrSitemeta(string $sql, string $prefix): ?string
    {
        global $wpdb;

        $result = null;
        if (false !== strpos($sql, 'DELETE o1 FROM ')) {
            $result = "DELETE FROM $wpdb->options WHERE option_id IN "
                . "(SELECT o1.option_id FROM $wpdb->options AS o1, $wpdb->options AS o2 "
                . "WHERE o1.option_name = o2.option_name "
                . "AND o1.option_id < o2.option_id)";
        } elseif (preg_match('/DELETE a, b FROM ' . preg_quote($prefix, '/') . 'options a, ' . preg_quote($prefix, '/') . 'options b/', $sql)) {
            $where = substr($sql, strpos($sql, self::WHERE) + 6);
            $where = rtrim($where, self::TRIMMABLE);
            $where = str_replace('AND b.option_value', 'AND b.option_value ~ \'^[0-9]+$\' AND CAST(b.option_value AS BIGINT)', $where);
            $where2 = strtr($where, ['a.' => 'b.', 'b.' => 'a.']);
            $result = "DELETE FROM {$wpdb->options} a USING {$wpdb->options} b WHERE "
                . '(' . $where . self::OR_CLAUSE . $where2 . ');';
        } elseif (preg_match('/DELETE a, b FROM ' . preg_quote($prefix, '/') . 'sitemeta a, ' . preg_quote($prefix, '/') . 'sitemeta b/', $sql)) {
            $where = substr($sql, strpos($sql, self::WHERE) + 6);
            $where = rtrim($where, self::TRIMMABLE);
            $where = str_replace('AND b.meta_value', 'AND b.meta_value ~ \'^[0-9]+$\' AND CAST(b.meta_value AS BIGINT)', $where);
            $where2 = strtr($where, ['a.' => 'b.', 'b.' => 'a.']);
            $table = $wpdb->sitemeta ?? ($prefix . 'sitemeta');
            $result = "DELETE FROM {$table} a USING {$table} b WHERE "
                . '(' . $where . self::OR_CLAUSE . $where2 . ');';
        }

        return $result;
    }

    private function rewriteGeneralOrSingle(string $sql, string $prefix): string
    {
        if (preg_match('/DELETE\s+(\w+),\s*(\w+)\s+FROM\s+(\w+)\s+(\w+),\s*(\w+)\s+(\w+)\s+WHERE/i', $sql, $matches)) {
            return $this->rewriteGeneralDelete($sql, $prefix, $matches);
        }
        // Single-table DELETE ... ORDER BY ... LIMIT is MySQL-specific.
        $sql = $this->rewriteSingleTableLimit($sql);
        return preg_replace('/\bREGEXP\b/i', '~*', $sql);
    }

    /**
     * MySQL multi-table DELETE with JOIN:
     * DELETE t1, t2 FROM t1 JOIN t2 ON ... WHERE ...
     * PostgreSQL cannot delete from several tables in one DELETE. Run one
     * DELETE per target table in data-modifying CTEs; all CTEs use the same
     * snapshot, so each sees the rows that matched the original join.
     */
    private function rewriteJoinDelete(string $sql): ?string
    {
        $parsed = $this->parseJoinDelete($sql);
        $parts = $parsed !== null ? $this->splitJoinDeleteRest($parsed['rest']) : null;
        if ($parts === null) {
            return null;
        }
        $targetIndexes = $this->findDeleteTargetIndexes($parsed['targets'], $parts['tables']);
        return empty($targetIndexes)
            ? null
            : $this->buildDeleteCtes($parts['tables'], $targetIndexes, $parts['conditions'], $parsed['where']);
    }

    private function parseJoinDelete(string $sql): ?array
    {
        $sql = rtrim(trim($sql), self::TRIMMABLE);
        if (!preg_match('/^DELETE\s+(.*?)\s+FROM\s+(.*)$/is', $sql, $m)) {
            return null;
        }
        $targetsRaw = trim($m[1]);
        $rest = trim($m[2]);
        if (stripos($targetsRaw, 'USING') !== false || preg_match('/\b(LEFT|RIGHT|INNER|CROSS)?\s*JOIN\b/i', $rest) === 0) {
            return null;
        }
        $where = null;
        $wherePos = SQLRewriteUtils::findTopLevelKeywordPosition($rest, 'WHERE');
        if ($wherePos !== null) {
            $where = trim(substr($rest, $wherePos + 5));
            $rest = trim(substr($rest, 0, $wherePos));
        }
        return ['targets' => $targetsRaw, 'rest' => $rest, 'where' => $where];
    }

    private function splitJoinDeleteRest(string $rest): ?array
    {
        $segments = preg_split('/\s+(?:(?:INNER|CROSS)\s+)?(?:LEFT|RIGHT)?\s*(?:OUTER\s+)?JOIN\s+/i', $rest);
        if ($segments === false || count($segments) < 2) {
            return null;
        }
        $tables = [];
        $conditions = [];
        foreach ($segments as $index => $segment) {
            $parsed = $this->parseJoinSegment($segment, $index);
            if ($parsed === null) {
                return null;
            }
            $tables[] = $parsed['table'];
            if ($parsed['condition'] !== null) {
                $conditions[] = $parsed['condition'];
            }
        }
        return ['tables' => $tables, 'conditions' => $conditions];
    }

    private function parseJoinSegment(string $segment, int $index): ?array
    {
        $segment = trim($segment);
        $condition = null;
        $onPos = $index === 0 ? null : SQLRewriteUtils::findTopLevelKeywordPosition($segment, 'ON');
        if ($onPos !== null) {
            $condition = trim(substr($segment, $onPos + 2));
            $segment = trim(substr($segment, 0, $onPos));
        }
        if (!preg_match('/^(`?[\w.]+`?)(?:\s+(?:AS\s+)?(`?\w+`?))?$/i', $segment, $tm)) {
            return null;
        }
        $table = trim($tm[1], '`"');
        $alias = isset($tm[2]) ? trim($tm[2], '`"') : null;
        if ($alias !== null && in_array(strtoupper($alias), ['ON', 'WHERE', 'JOIN', 'USING', 'SET'], true)) {
            $alias = null;
        }
        return [
            'table' => ['table' => $table, 'alias' => $alias],
            'condition' => $condition,
        ];
    }

    private function findDeleteTargetIndexes(string $targetsRaw, array $tables): ?array
    {
        $targetIndexes = [];
        foreach (SQLRewriteUtils::splitTopLevel($targetsRaw, ',') as $target) {
            $target = trim($target);
            $target = preg_replace('/\.\*$/', '', $target);
            $target = trim($target, '`"');
            if ($target === '') {
                continue;
            }
            $found = $this->findTableIndex($tables, $target);
            if ($found === null) {
                return null;
            }
            $targetIndexes[$found] = true;
        }
        return $targetIndexes;
    }

    private function findTableIndex(array $tables, string $target): ?int
    {
        foreach ($tables as $index => $table) {
            if ($table['alias'] !== null && strcasecmp($table['alias'], $target) === 0) {
                return $index;
            }
        }
        foreach ($tables as $index => $table) {
            if (strcasecmp($table['table'], $target) === 0) {
                return $index;
            }
        }
        return null;
    }

    private function buildDeleteCtes(array $tables, array $targetIndexes, array $conditions, ?string $where): string
    {
        $ctes = [];
        $i = 0;
        foreach (array_keys($targetIndexes) as $targetIndex) {
            $cteSql = $this->buildDeleteCteSql($tables, $targetIndex, $conditions, $where);
            $ctes[] = 'pg4wp_del_' . $i . ' AS (' . $cteSql . ' RETURNING 1)';
            $i++;
        }
        return 'WITH ' . implode(', ', $ctes) . ' SELECT 1';
    }

    private function buildDeleteCteSql(array $tables, int $targetIndex, array $conditions, ?string $where): string
    {
        $targetDecl = $this->tableDecl($tables[$targetIndex]);
        $using = [];
        foreach ($tables as $index => $table) {
            if ($index !== $targetIndex) {
                $using[] = $this->tableDecl($table);
            }
        }
        $allConditions = $conditions;
        if ($where !== null && $where !== '') {
            $allConditions[] = $where;
        }
        $whereSql = empty($allConditions)
            ? ''
            : ' WHERE ' . implode(' AND ', array_map(fn ($c) => '(' . trim($c) . ')', $allConditions));
        $delete = 'DELETE FROM ' . $targetDecl;
        if (!empty($using)) {
            $delete .= ' USING ' . implode(', ', $using);
        }
        return $delete . $whereSql;
    }

    private function tableDecl(array $table): string
    {
        return $table['alias'] !== null
            ? $table['table'] . ' AS ' . $table['alias']
            : $table['table'];
    }

    private function rewriteSingleTableLimit(string $sql): string
    {
        if (stripos($sql, 'LIMIT') === false) {
            return $sql;
        }
        if (!preg_match('/^\s*DELETE\s+FROM\s+([^\s]+)\s+(.*?)\s*LIMIT\s+(\d+)(?:\s*,\s*(\d+))?\s*;?\s*$/is', $sql, $m)) {
            return $sql;
        }
        $table = $m[1];
        $body = trim($m[2]);
        $offset = isset($m[4]) && $m[4] !== '' ? (int) $m[3] : 0;
        $limit = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : (int) $m[3];
        [$where, $order] = $this->splitDeleteWhereOrder($body);
        $sub = 'SELECT ctid FROM ' . $table
            . ($where !== null ? ' WHERE ' . $where : '')
            . ($order !== null ? ' ORDER BY ' . $order : '')
            . ' LIMIT ' . $limit
            . ($offset > 0 ? ' OFFSET ' . $offset : '');
        return 'DELETE FROM ' . $table . ' WHERE ctid IN (' . $sub . ')';
    }

    private function splitDeleteWhereOrder(string $body): array
    {
        $where = null;
        $order = null;
        $pos = stripos($body, 'ORDER BY');
        if ($pos !== false) {
            $order = trim(substr($body, $pos + 8));
            $body = trim(substr($body, 0, $pos));
        }
        if (preg_match('/^WHERE\s+(.*)$/is', $body, $wm)) {
            $where = trim($wm[1]);
        } elseif ($body !== '') {
            $where = $body;
        }
        return [$where, $order];
    }

    private function rewriteGeneralDelete(string $sql, string $prefix, array $matches): string
    {
        global $wpdb;

        $firstTable = $matches[3];
        $firstTableAlias = $matches[4];
        $secondTable = $matches[5];
        $secondTableAlias = $matches[6];

        $where = substr($sql, strpos($sql, self::WHERE) + 6);
        $where = rtrim($where, self::TRIMMABLE);

        foreach ([$firstTable, $secondTable] as $index => $tableName) {
            $baseTableName = preg_replace('/^' . preg_quote($prefix, '/') . '/', '', $tableName);
            if (isset($wpdb->$baseTableName)) {
                if ($index === 0) {
                    $firstTable = $wpdb->$baseTableName;
                } else {
                    $secondTable = $wpdb->$baseTableName;
                }
            }
        }

        return "DELETE FROM $firstTable $firstTableAlias USING $secondTable $secondTableAlias WHERE $where;";
    }
}
