#!/usr/bin/env bash
# Run pg4wp SQL compatibility tests against throwaway PostgreSQL and MySQL containers.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PG_NAME="pg4wp-harness-pg"
MYSQL_NAME="pg4wp-harness-mysql"

if ! command -v docker >/dev/null 2>&1; then
  echo "docker is required for the SQL harness" >&2
  exit 2
fi

if ! command -v php >/dev/null 2>&1; then
  echo "php with the pgsql extension is required for the SQL harness" >&2
  exit 2
fi

if ! php -m | grep -qi '^pgsql$'; then
  echo "the PHP CLI must have the pgsql extension" >&2
  exit 2
fi

start_pg() {
  docker rm -f "$PG_NAME" >/dev/null 2>&1 || true
  docker run -d --name "$PG_NAME" \
    -e POSTGRES_PASSWORD=pg4wp -e POSTGRES_USER=pg4wp -e POSTGRES_DB=pg4wp \
    -p 127.0.0.1:15432:5432 postgres:16-alpine >/dev/null
  for _ in $(seq 1 40); do
    docker exec "$PG_NAME" pg_isready -U pg4wp -d pg4wp >/dev/null 2>&1 && return 0
    sleep 1
  done
  echo "PostgreSQL test container did not become ready" >&2
  exit 1
}

start_mysql() {
  docker rm -f "$MYSQL_NAME" >/dev/null 2>&1 || true
  docker run -d --name "$MYSQL_NAME" \
    -e MYSQL_ROOT_PASSWORD=pg4wp -e MYSQL_DATABASE=pg4wp \
    -e MYSQL_USER=pg4wp -e MYSQL_PASSWORD=pg4wp \
    -p 127.0.0.1:13306:3306 mysql:8.4 >/dev/null
  for _ in $(seq 1 60); do
    docker exec -e MYSQL_PWD=pg4wp "$MYSQL_NAME" mysqladmin ping -h127.0.0.1 -uroot >/dev/null 2>&1 && return 0
    sleep 1
  done
  echo "MySQL test container did not become ready" >&2
  exit 1
}

cleanup() {
  if [[ "${KEEP_HARNESS:-0}" != "1" ]]; then
    docker rm -f "$PG_NAME" "$MYSQL_NAME" >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

start_pg
start_mysql

cd "$ROOT"
php tests/sql-harness/run.php "$@"
