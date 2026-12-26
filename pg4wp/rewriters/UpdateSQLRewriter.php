<?php

class UpdateSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());
        $sql = preg_replace('/^\s*UPDATE\s+IGNORE\b/i', 'UPDATE', $sql);

        $joinUpdate = $this->rewriteJoinUpdate($sql);
        if ($joinUpdate !== null) {
            $sql = $joinUpdate;
        } else {
            $sql = $this->rewriteLimitUpdate($sql);
        }

        $sql = $this->normalizeOptionNull($sql);
        $sql = SQLRewriteUtils::rewriteCastTypes($sql);

        // For correct backtick removal on assignment targets.
        $sql = preg_replace('/ *`([^` ]+)` *=/', ' $1 =', $sql);

        // Those are used when we need to set the date to now() in gmt time
        $sql = str_replace("'0000-00-00 00:00:00'", 'now() AT TIME ZONE \'gmt\'', $sql);

        // For correct ID quoting
        return preg_replace('/([,\s]) *([^ \']*ID[^ \']*) *=/', '$1 "$2" =', $sql);
    }

    private function rewriteJoinUpdate(string $sql): ?string
    {
        if (!preg_match('/^UPDATE\s+([^\s]+)\s+([^\s]+)\s+JOIN\s+(.+?)\s+ON\s+(.+?)\s+SET\s+(.+?)\s*;?\s*$/is', $sql, $m)) {
            return null;
        }
        $table = $m[1];
        $alias = $m[2];
        $joinTable = $m[3];
        $condition = $m[4];
        $set = $m[5];
        $where = null;
        $wherePos = $this->findTopLevelKeyword($set, 'WHERE');
        if ($wherePos !== false) {
            $where = trim(substr($set, $wherePos + 5));
            $set = trim(substr($set, 0, $wherePos));
        }
        // PostgreSQL does not allow a table alias qualifier on the SET target.
        $set = preg_replace('/^\s*' . preg_quote($alias, '/') . '\./', '', $set);
        $set = preg_replace('/(,\s*)' . preg_quote($alias, '/') . '\./', '$1', $set);
        $sql = 'UPDATE ' . $table . ' AS ' . $alias . ' SET ' . $set . ' FROM ' . $joinTable . ' WHERE ' . $condition;
        if ($where !== null) {
            $sql .= ' AND (' . $where . ')';
        }
        return $sql;
    }

    private function rewriteLimitUpdate(string $sql): string
    {
        $limitPos = $this->findTopLevelKeyword($sql, 'LIMIT');
        if ($limitPos === false || !preg_match('/^UPDATE\s+([^\s]+)\s+SET\s+(.*)\s+LIMIT\s+(\d+)(?:\s*,\s*(\d+))?\s*;?\s*$/is', $sql, $lm)) {
            return $sql;
        }
        $table = $lm[1];
        $set = $lm[2];
        $offset = isset($lm[4]) && $lm[4] !== '' ? (int) $lm[3] : 0;
        $limit = isset($lm[4]) && $lm[4] !== '' ? (int) $lm[4] : (int) $lm[3];
        [$set, $where, $order] = $this->splitSetWhereOrder($set);
        $order = $order !== null ? preg_replace('/\bID\b/', '"ID"', $order) : null;
        $sub = 'SELECT ctid FROM ' . $table
            . ($where !== null ? ' WHERE ' . $where : '')
            . ($order !== null ? ' ORDER BY ' . $order : '')
            . ' LIMIT ' . $limit
            . ($offset > 0 ? ' OFFSET ' . $offset : '');
        return 'UPDATE ' . $table . ' SET ' . $set . ' WHERE ctid IN (' . $sub . ')';
    }

    private function splitSetWhereOrder(string $set): array
    {
        $where = null;
        $order = null;
        $wherePos = $this->findTopLevelKeyword($set, 'WHERE');
        if ($wherePos !== false) {
            $wherePart = trim(substr($set, $wherePos + 5));
            $orderPos = $this->findTopLevelKeyword($wherePart, 'ORDER BY');
            if ($orderPos !== false) {
                $where = trim(substr($wherePart, 0, $orderPos));
                $order = trim(substr($wherePart, $orderPos + 8));
            } else {
                $where = $wherePart;
            }
            $set = trim(substr($set, 0, $wherePos));
        } else {
            $orderPos = $this->findTopLevelKeyword($set, 'ORDER BY');
            if ($orderPos !== false) {
                $order = trim(substr($set, $orderPos + 8));
                $set = trim(substr($set, 0, $orderPos));
            }
        }
        return [$set, $where, $order];
    }

    private function normalizeOptionNull(string $sql): string
    {
        // Fix update wp_options with a NULL value (WordPress expects '' on Postgres).
        return preg_replace(
            "/UPDATE\s+`?wp_options`?\s+SET\s+`?option_value`?\s*=\s*NULL\s+WHERE\s+`?option_name`?\s*=\s*'(.+)'/i",
            "UPDATE `wp_options` SET `option_value` = '' WHERE `option_name` = '$1'",
            $sql
        );
    }

    private function findTopLevelKeyword(string $sql, string $keyword): int|false
    {
        $position = SQLRewriteUtils::findTopLevelKeywordPosition($sql, $keyword);
        return $position === null ? false : $position;
    }
}
