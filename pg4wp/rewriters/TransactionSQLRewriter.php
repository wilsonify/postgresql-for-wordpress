<?php

class TransactionSQLRewriter extends AbstractSQLRewriter
{
    public function rewrite(): string
    {
        $sql = strtoupper(trim($this->original()));
        if (str_starts_with($sql, 'START TRANSACTION') || str_starts_with($sql, 'BEGIN')) {
            return 'BEGIN';
        }
        if (str_starts_with($sql, 'COMMIT')) {
            return 'COMMIT';
        }
        if (str_starts_with($sql, 'ROLLBACK')) {
            return 'ROLLBACK';
        }
        return $this->original();
    }
}
