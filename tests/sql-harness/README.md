# SQL compatibility harness

This harness runs the same SQL through MySQL 8 and through pg4wp's rewriters
against PostgreSQL. It catches translation errors and wrong results without
installing WordPress.

Requirements: Docker, and a PHP CLI with the `pgsql` extension. On Windows,
run it from WSL where PHP and Docker are available.

```bash
bash tests/sql-harness/run.sh
CASE_FILTER=sessions bash tests/sql-harness/run.sh
KEEP_HARNESS=1 bash tests/sql-harness/run.sh   # keep containers for debugging
```

The script starts throwaway `postgres:16-alpine` and `mysql:8.4` containers on
ports `15432` and `13306`, runs `tests/sql-harness/run.php`, and removes the
containers on exit. Each case is independent: setup statements and steps run
on MySQL as written and on PostgreSQL after `pg4wp_rewrite()`.

Add a case in `cases.php`. Set `ordered` when the query has `ORDER BY`, and
`compare: false` with `expect_pg_rows`, `expect_pg_row_count`, or
`expect_pg_row_count_min` for metadata queries where MySQL and PostgreSQL return
different server-specific metadata. Set `allow_mysql_error` when MySQL itself
rejects a query that WordPress or WooCommerce still sends (for example
`DISTINCT ... ORDER BY` on a column that is not in the select list).

Steps use one MySQL connection per case, so session state such as
`SQL_CALC_FOUND_ROWS`/`FOUND_ROWS()` and `LAST_INSERT_ID()` behaves as it does
in WordPress. MySQL 8.4 ignores `SQL_CALC_FOUND_ROWS`; that case checks pg4wp's
total count directly. Cases currently cover 62 scenarios, including
non-strict `GROUP BY` select wrapping, aggregate expressions with joined
columns, numeric `CASE WHEN` conditions with `EXISTS`, `SUM(meta_value)`
casts, uppercase and lowercase core `ID` references, string-literal aliases,
`information_schema` table sizes, `SHOW KEYS`, `SQL_BIG_SELECTS`, and unknown
`SET SESSION` variables; extend this file when a new WordPress or WooCommerce
query shape appears.
