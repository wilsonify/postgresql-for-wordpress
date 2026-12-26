<?php

class UpdateSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        global $wpdb;

        $sql = trim($this->original());
        $sql = preg_replace('/^\s*UPDATE\s+IGNORE\b/i', 'UPDATE', $sql);

        // MySQL multi-table UPDATE ... JOIN ... ON ... SET ... used by Action Scheduler.
        if (preg_match('/^UPDATE\s+([^\s]+)\s+([^\s]+)\s+JOIN\s+(.+?)\s+ON\s+(.+?)\s+SET\s+(.+?)\s*;?\s*$/is', $sql, $m)) {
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
            $aliasMap = [];
            if ($alias !== '' && strcasecmp($alias, 'SET') !== 0) {
                $aliasMap[$alias] = $table;
            }
            $sql = 'UPDATE ' . $table . ' AS ' . $alias . ' SET ' . $set . ' FROM ' . $joinTable . ' WHERE ' . $condition;
            if ($where !== null) {
                $sql .= ' AND (' . $where . ')';
            }
        }

        // MySQL allows UPDATE ... ORDER BY ... LIMIT and UPDATE ... LIMIT.
        // PostgreSQL does not, so update the same ctid rows through a subquery.
        $limitPos = $this->findTopLevelKeyword($sql, 'LIMIT');
        if ($limitPos !== false && preg_match('/^UPDATE\s+([^\s]+)\s+SET\s+(.*)$/is', $sql, $upd)) {
            $table = $upd[1];
            $rest = $upd[2];
            if (preg_match('/^UPDATE\s+([^\s]+)\s+SET\s+(.*)\s+LIMIT\s+(\d+)(?:\s*,\s*(\d+))?\s*;?\s*$/is', $sql, $lm)) {
                $table = $lm[1];
                $set = $lm[2];
                $offset = isset($lm[4]) && $lm[4] !== '' ? (int) $lm[3] : 0;
                $limit = isset($lm[4]) && $lm[4] !== '' ? (int) $lm[4] : (int) $lm[3];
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
                $order = $order !== null ? preg_replace('/\bID\b/', '"ID"', $order) : null;
                $sub = 'SELECT ctid FROM ' . $table . ($where !== null ? ' WHERE ' . $where : '') . ($order !== null ? ' ORDER BY ' . $order : '') . ' LIMIT ' . $limit . ($offset > 0 ? ' OFFSET ' . $offset : '');
                $sql = 'UPDATE ' . $table . ' SET ' . $set . ' WHERE ctid IN (' . $sub . ')';
            }
        }

        // Fix update wp_options with a NULL value (WordPress expects '' on Postgres).
        $sql = preg_replace(
            "/UPDATE\s+`?wp_options`?\s+SET\s+`?option_value`?\s*=\s*NULL\s+WHERE\s+`?option_name`?\s*=\s*'(.+)'/i",
            "UPDATE `wp_options` SET `option_value` = '' WHERE `option_name` = '$1'",
            $sql
        );

        // CAST(... AS BINARY) and other MySQL casts.
        $sql = SQLRewriteUtils::rewriteCastTypes($sql);

        // For correct backtick removal on assignment targets.
        $sql = preg_replace('/[ ]*`([^` ]+)`[ ]*=/', ' $1 =', $sql);

        // Those are used when we need to set the date to now() in gmt time
        $sql = str_replace("'0000-00-00 00:00:00'", 'now() AT TIME ZONE \'gmt\'', $sql);

        // For correct ID quoting
        $sql = preg_replace('/(,|\s)[ ]*([^ \']*ID[^ \']*)[ ]*=/', '$1 "$2" =', $sql);

        return $sql;
    }

    private function findTopLevelKeyword(string $sql, string $keyword): int|false
    {
        $needle = strtoupper($keyword);
        $len = strlen($sql);
        $quote = null;
        $depth = 0;

        for ($i = 0; $i < $len; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                if ($char === $quote) {
                    if ($quote === "'" && $i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    if ($i > 0 && $sql[$i - 1] === '\\') {
                        continue;
                    }
                    $quote = null;
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
                continue;
            }
            if ($char === ')') {
                $depth--;
                continue;
            }
            if ($depth === 0 && strtoupper(substr($sql, $i, strlen($needle))) === $needle) {
                $before = $i > 0 ? $sql[$i - 1] : ' ';
                $after = $i + strlen($needle) < $len ? $sql[$i + strlen($needle)] : ' ';
                if (!preg_match('/[A-Za-z0-9_]/', $before) && !preg_match('/[A-Za-z0-9_]/', $after)) {
                    return $i;
                }
            }
        }

        return false;
    }
}
