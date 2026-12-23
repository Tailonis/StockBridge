<?php

declare(strict_types=1);
use StockBridge\Domain\Problem;
use StockBridge\Http\Auth;
use StockBridge\Http\Controller;
use StockBridge\Infrastructure\Db;

header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
$request = bin2hex(random_bytes(12));
header("X-Request-ID: $request");
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/') {
    require __DIR__ . '/../templates/app.html';
    exit;
}
header('Content-Type: application/json');
try {
    require __DIR__ . '/../vendor/autoload.php';
    $db = new Db();
    if ($path === '/health') {
        $db->one('SELECT id FROM users LIMIT 1');
        echo '{"ok":true}';
        exit;
    }
    if (!is_string($path) || strlen($path) > 120 || !preg_match('~^/(api/v1|ui)/([a-z0-9/-]+)$~D', $path, $match)) {
        throw new Problem('Unknown endpoint', 404);
    }
    $api = $match[1] === 'api/v1';
    $path = $match[2];
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['GET', 'POST', 'PATCH'], true)) {
        header('Allow: GET, POST, PATCH');

        throw new Problem('Unsupported method', 405);
    }
    $auth = new Auth($db);
    if (!$api) {
        session_start(['use_strict_mode' => 1, 'cookie_httponly' => 1, 'cookie_secure' => isset($_SERVER['HTTPS']), 'cookie_samesite' => 'Strict']);
        $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
        if ($method !== 'GET' && !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            throw new Problem('Session expired', 403);
        }
    }
    $a = $_GET;
    if ($method !== 'GET') {
        if ($path === 'imports') {
            if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'multipart/form-data') {
                throw new Problem('Multipart form required', 415);
            }
            $a = $_POST;
        } else {
            if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
                throw new Problem('JSON required', 415);
            }
            $raw = file_get_contents('php://input', false, null, 0, 1048577);
            if (strlen((string) $raw) > 1048576) {
                throw new Problem('Payload too large', 413);
            }
            $body = json_decode((string) $raw, false, 32);
            if (!$body instanceof stdClass) {
                throw new Problem('Malformed JSON object', 400);
            }
            $a = (array) $body;
        }
    }
    if (!$api && $path === 'csrf' && $method === 'GET') {
        $data = ['csrf' => $_SESSION['csrf']];
    } elseif (!$api && $path === 'login' && $method === 'POST') {
        if (!is_string($a['login'] ?? '') || !is_string($a['password'] ?? '')) {
            throw new Problem('Invalid credentials', 401);
        }
        $data = $auth->login((string) ($a['login'] ?? ''), (string) ($a['password'] ?? ''), $_SERVER['REMOTE_ADDR']);
        $data['csrf'] = $_SESSION['csrf'];
    } elseif (!$api && $path === 'logout' && $method === 'POST') {
        // Give every reloading tab the same new anonymous session and CSRF token.
        session_regenerate_id(true);
        $_SESSION = ['csrf' => bin2hex(random_bytes(24))];
        $data = [];
    } else {
        $u = $auth->user($api);
        if (!$api) {
            session_write_close();
        }
        $data = (new Controller($db))->dispatch($method, $path, $a, $u, $api ? 'token' . $u['token'] : 'session' . $u['id']);
        if ($method === 'POST' && in_array($path, ['products', 'orders', 'imports'], true)) {
            http_response_code(201);
        }
    }
    echo json_encode(['data' => $data, 'request_id' => $request], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $status = 500;
    $message = 'Internal error';
    $field = 'request';
    if ($e instanceof Problem) {
        $status = $e->getCode();
        $message = $e->getMessage();
        $field = $e->field;
    } elseif ($e instanceof mysqli_sql_exception && in_array($e->getCode(), [1062, 1452, 1205, 1213], true)) {
        $status = match($e->getCode()) {
            1062 => 409,1452 => 422,default => 503
        };
        $message = match($status) {
            409 => 'Duplicate record',422 => 'Unknown reference',default => 'Temporarily busy'
        };
    } else {
        error_log(json_encode(['request' => $request, 'exception' => $e::class, 'code' => $e->getCode()]) ?: 'error');
    }
    if ($status === 401 && ($api ?? false)) {
        header('WWW-Authenticate: Bearer');
    }
    http_response_code($status);
    echo json_encode(['error' => compact('message', 'field'), 'request_id' => $request]);
}
