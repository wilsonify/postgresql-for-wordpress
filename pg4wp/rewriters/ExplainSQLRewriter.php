<?php

class ExplainSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = trim($this->original());
        if (preg_match('/^EXPLAIN\s+(?:EXTENDED\s+)?(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql, $matches)) {
            $inner = preg_replace('/^EXPLAIN\s+(?:EXTENDED\s+)?/i', '', $sql, 1);
            $type = strtoupper($matches[1]);
            switch ($type) {
                case 'SELECT':
                    $inner = (new SelectSQLRewriter($inner))->rewrite();
                    break;
                case 'INSERT':
                    $inner = (new InsertSQLRewriter($inner))->rewrite();
                    break;
                case 'UPDATE':
                    $inner = (new UpdateSQLRewriter($inner))->rewrite();
                    break;
                case 'DELETE':
                    $inner = (new DeleteSQLRewriter($inner))->rewrite();
                    break;
                case 'REPLACE':
                    $inner = (new ReplaceIntoSQLRewriter($inner))->rewrite();
                    break;
                default:
                    break;
            }
            return 'EXPLAIN ' . $inner;
        }

        return 'EXPLAIN ' . $sql;
    }
}
