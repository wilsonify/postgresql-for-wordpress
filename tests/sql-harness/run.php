<?php

require_once __DIR__ . '/bootstrap.php';

$pgHost = getenv('PGHOST') ?: '127.0.0.1';
$pgPort = getenv('PGPORT') ?: '15432';
$pgUser = getenv('PGUSER') ?: 'pg4wp';
$pgPass = getenv('PGPASSWORD') ?: 'pg4wp';
$pgDb = getenv('PGDATABASE') ?: 'pg4wp';
$mysqlContainer = getenv('MYSQL_CONTAINER') ?: 'pg4wp-harness-mysql';
$mysqlUser = getenv('MYSQL_USER') ?: 'pg4wp';
$mysqlPass = getenv('MYSQL_PASSWORD') ?: 'pg4wp';
$mysqlDb = getenv('MYSQL_DATABASE') ?: 'pg4wp';

$pg = @pg_connect("host=$pgHost port=$pgPort user=$pgUser password=$pgPass dbname=$pgDb");
if (!$pg) {
    fwrite(STDERR, "Cannot connect to PostgreSQL at $pgHost:$pgPort/$pgDb\n");
    exit(2);
}

function run_mysql(string $sql): array
{
    global $mysqlContainer, $mysqlUser, $mysqlPass, $mysqlDb;
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $cmd = ['docker', 'exec', '-i', '-e', 'MYSQL_PWD=' . $mysqlPass, $mysqlContainer,
        'mysql', '-u' . $mysqlUser, '-N', '-B', '--raw', '--default-character-set=utf8mb4', $mysqlDb];
    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['error' => 'cannot start docker mysql client', 'rows' => []];
    }
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        return ['error' => trim($err), 'rows' => []];
    }
    $rows = [];
    if (trim($out) !== '') {
        foreach (explode("\n", rtrim($out, "\r\n")) as $line) {
            $rows[] = explode("\t", rtrim($line, "\r"));
        }
    }
    return ['error' => null, 'rows' => $rows];
}

function run_mysql_steps(array $steps): array
{
    global $mysqlContainer, $mysqlUser, $mysqlPass, $mysqlDb;
    $marker = '__PG4WP_STEP_SEP__';
    $combined = '';
    foreach ($steps as $sql) {
        $combined .= rtrim(trim($sql), ';') . ";\nSELECT '$marker';\n";
    }
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $cmd = ['docker', 'exec', '-i', '-e', 'MYSQL_PWD=' . $mysqlPass, $mysqlContainer,
        'mysql', '-u' . $mysqlUser, '-N', '-B', '--raw', '--default-character-set=utf8mb4', $mysqlDb];
    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['error' => 'cannot start docker mysql client', 'steps' => []];
    }
    fwrite($pipes[0], $combined);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        return ['error' => trim($err), 'steps' => []];
    }
    $results = [];
    $current = [];
    foreach (explode("\n", rtrim($out, "\r\n")) as $line) {
        $line = rtrim($line, "\r");
        if ($line === $marker) {
            $results[] = $current;
            $current = [];
            continue;
        }
        $current[] = explode("\t", $line);
    }
    return ['error' => null, 'steps' => $results];
}

function run_pg($conn, string $mysqlSql): array
{
    try {
        $rewritten = pg4wp_rewrite($mysqlSql);
    } catch (Throwable $e) {
        return ['error' => 'rewrite error: ' . $e->getMessage(), 'rewritten' => '', 'rows' => []];
    }
    $result = @pg_query($conn, $rewritten);
    if ($result === false) {
        return ['error' => pg_last_error($conn), 'rewritten' => $rewritten, 'rows' => []];
    }
    $rows = [];
    if (pg_num_fields($result) > 0) {
        while ($row = pg_fetch_row($result)) {
            $rows[] = array_map(function ($v) {
                if ($v === null) {
                    return 'NULL';
                }
                return trim((string) $v);
            }, $row);
        }
    }
    return ['error' => null, 'rewritten' => $rewritten, 'rows' => $rows];
}

function normalize_rows(array $rows, bool $ordered): array
{
    $normalized = [];
    foreach ($rows as $row) {
        $normalized[] = array_map(function ($v) {
            $v = trim((string) $v);
            if ($v === 't') {
                return '1';
            }
            if ($v === 'f') {
                return '0';
            }
            if (is_numeric($v)) {
                $n = (float) $v;
                if (abs($n - round($n)) < 1e-9) {
                    return (string) (int) round($n);
                }
                return rtrim(rtrim(sprintf('%.8F', $n), '0'), '.');
            }
            return $v;
        }, $row);
    }
    if (!$ordered) {
        sort($normalized);
    }
    return $normalized;
}

function print_rows(array $rows): string
{
    return json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

$cases = require __DIR__ . '/cases.php';
$pass = 0;
$fail = 0;
$filter = getenv('CASE_FILTER') ?: '';

foreach ($cases as $case) {
    $name = $case['name'] ?? 'unnamed';
    if ($filter !== '' && stripos($name, $filter) === false) {
        continue;
    }

    // Clean each case's tables in both engines when setup starts with DROP.
    $setup = $case['setup'] ?? [];
    $steps = $case['steps'] ?? (isset($case['sql']) ? [$case['sql']] : []);
    $compare = $case['compare'] ?? true;
    $ordered = $case['ordered'] ?? false;
    $errors = [];
    $lastPg = ['rows' => [], 'rewritten' => ''];
    $lastMy = ['rows' => [], 'rewritten' => ''];

    foreach ($setup as $sql) {
        $my = run_mysql($sql);
        if ($my['error'] !== null) {
            $errors[] = "MySQL setup failed: {$my['error']} :: $sql";
        }
        $pgRes = run_pg($pg, $sql);
        if ($pgRes['error'] !== null) {
            $errors[] = "PG setup failed: {$pgRes['error']} :: {$pgRes['rewritten']} :: $sql";
        }
    }

    $mysqlSteps = run_mysql_steps($steps);
    if ($mysqlSteps['error'] !== null && empty($case['allow_mysql_error'])) {
        $errors[] = "MySQL failed: {$mysqlSteps['error']} :: " . implode('; ', $steps);
    }
    foreach ($steps as $index => $sql) {
        $pgRes = run_pg($pg, $sql);
        if ($pgRes['error'] !== null) {
            $errors[] = "PG failed: {$pgRes['error']} :: {$pgRes['rewritten']} :: $sql";
        }
        $lastPg = $pgRes;
        if ($mysqlSteps['error'] === null && isset($mysqlSteps['steps'][$index])) {
            $lastMy = ['rows' => $mysqlSteps['steps'][$index], 'rewritten' => '' ]; 
        }
    }

    if (!empty($case['expect_error_pg'])) {
        if (empty($errors) || !preg_match('/PG failed|rewrite error/', implode("\n", $errors))) {
            $errors[] = "Expected a PG failure, but all statements succeeded";
        }
    }

    if (isset($case['expect_pg_rows'])) {
        $expected = normalize_rows($case['expect_pg_rows'], $ordered);
        $actual = normalize_rows($lastPg['rows'], $ordered);
        if ($expected !== $actual) {
            $errors[] = "PG rows mismatch: expected " . print_rows($expected) . " got " . print_rows($actual);
        }
    }

    if (isset($case['expect_pg_row_count'])) {
        if (count($lastPg['rows']) !== $case['expect_pg_row_count']) {
            $errors[] = "PG row count mismatch: expected {$case['expect_pg_row_count']} got " . count($lastPg['rows']);
        }
    }
    if (isset($case['expect_pg_row_count_min'])) {
        if (count($lastPg['rows']) < $case['expect_pg_row_count_min']) {
            $errors[] = "PG row count too small: expected at least {$case['expect_pg_row_count_min']} got " . count($lastPg['rows']);
        }
    }

    if (isset($case['expect_pg_column'])) {
        $index = $case['expect_pg_column']['index'];
        $actual = [];
        foreach ($lastPg['rows'] as $row) {
            $actual[] = $row[$index] ?? null;
        }
        $actual = normalize_rows(array_map(fn ($v) => [$v], $actual), true);
        $expected = normalize_rows(array_map(fn ($v) => [$v], $case['expect_pg_column']['values']), true);
        if ($expected !== $actual) {
            $errors[] = "PG column mismatch: expected " . print_rows($expected) . " got " . print_rows($actual);
        }
    }

    if ($compare && empty($errors)) {
        $expected = normalize_rows($lastMy['rows'], $ordered);
        $actual = normalize_rows($lastPg['rows'], $ordered);
        if ($expected !== $actual) {
            $errors[] = "Result mismatch:\n  mysql: " . print_rows($expected) . "\n  pg:    " . print_rows($actual);
        }
    }

    if (!empty($errors)) {
        $fail++;
        echo "FAIL $name\n";
        foreach ($errors as $error) {
            echo "  $error\n";
        }
        if ($lastPg['rewritten'] !== '') {
            echo "  rewritten: {$lastPg['rewritten']}\n";
        }
    } else {
        $pass++;
        echo "PASS $name\n";
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
