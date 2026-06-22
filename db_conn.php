<?php
declare(strict_types=1);

// Hide errors in production; log them instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/**
 * Minimal .env loader. Reads KEY=VALUE lines, ignores comments and blanks,
 * supports optional surrounding single/double quotes. Existing environment
 * variables take precedence and are not overwritten.
 */
function load_env(string $path) {
    if (!is_readable($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $eq = strpos($line, '=');
        if ($eq === false) {
            continue;
        }
        $key = trim(substr($line, 0, $eq));
        $val = trim(substr($line, $eq + 1));
        if ($key === '' || !preg_match('/^[A-Z_][A-Z0-9_]*$/i', $key)) {
            continue;
        }
        $len = strlen($val);
        if ($len >= 2) {
            $first = $val[0];
            $last  = $val[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $val = substr($val, 1, -1);
            }
        }
        if (getenv($key) === false) {
            putenv("$key=$val");
            $_ENV[$key] = $val;
        }
    }
}

load_env(__DIR__ . '/.env');

$mysql_username = getenv('DB_USER');
$mysql_password = getenv('DB_PASS');
$db_name        = getenv('DB_NAME');
$host           = getenv('DB_HOST');

try {
    $dbConn = mysqli_connect($host, $mysql_username, $mysql_password, $db_name);
    mysqli_set_charset($dbConn, 'utf8mb4');
} catch (Throwable $e) {
    error_log('DB connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Service temporarily unavailable.');
}

/**
 * Run a parameterized SELECT and return all rows.
 */
function db_select(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    $stmt = mysqli_prepare($conn, $sql);
    if ($stmt === false) {
        error_log('Prepare failed: ' . mysqli_error($conn) . ' SQL: ' . $sql);
        return [];
    }
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    mysqli_stmt_close($stmt);
    return $rows;
}

/**
 * Run a parameterized SELECT and return the first row, or null.
 */
function db_select_one(mysqli $conn, string $sql, string $types = '', array $params = []) {
    $rows = db_select($conn, $sql, $types, $params);
    return $rows[0] ?? null;
}

/**
 * Run a parameterized INSERT/UPDATE/DELETE and return affected rows.
 */
function db_execute(mysqli $conn, string $sql, string $types = '', array $params = []): int {
    $stmt = mysqli_prepare($conn, $sql);
    if ($stmt === false) {
        error_log('Prepare failed: ' . mysqli_error($conn) . ' SQL: ' . $sql);
        return 0;
    }
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $affected = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    return $affected;
}

/**
 * Escape for HTML output.
 */
function h($v) {
    if ($v === null) return '';
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * CSRF token helpers.
 */
function ensure_session() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $params = session_get_cookie_params();
        session_set_cookie_params(
            $params['lifetime'],
            $params['path'],
            $params['domain'],
            !empty($_SERVER['HTTPS']),
            true
        );
        session_start();
    }
}

function csrf_token(): string {
    ensure_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_verify($token): bool {
    ensure_session();
    return !empty($_SESSION['csrf_token'])
        && is_string($token)
        && hash_equals($_SESSION['csrf_token'], $token);
}
