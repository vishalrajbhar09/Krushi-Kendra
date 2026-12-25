<?php

declare(strict_types=1);

require_once __DIR__ . '/backend/src/autoload.php';

use KrushiKendra\AppException;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Http;
use KrushiKendra\Router;

date_default_timezone_set('Asia/Kolkata');

$requestId = Http::requestId();

try {
    $config = Config::fromEnv($_ENV + $_SERVER);
    $db = new Database($config);
    $pdo = $db->pdo();

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $path = Router::normalizePath((string) ($_SERVER['REQUEST_URI'] ?? '/'));
    $headers = Http::requestHeaders();
    $query = $_GET;
    $body = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? Http::readJsonBody() : [];

    // Ensure schema exists on first run if database is empty, without DDL overhead on normal requests.
    try {
        $result = Router::handleForTest($method, $path, $pdo, $config, $body, $headers, $query, $_COOKIE);
    } catch (\PDOException $pdoEx) {
        if ($pdoEx->getCode() === '42S02') {
            Bootstrap::migrate($pdo);
            if ($config->demoMode) {
                Bootstrap::seedDemo($pdo);
            }
            $result = Router::handleForTest($method, $path, $pdo, $config, $body, $headers, $query, $_COOKIE);
        } else {
            throw $pdoEx;
        }
    }

    $isAuthLogin = $method === 'POST' && ($path === '/v1/auth/login' || $path === '/v1/farmer/auth/login');
    $isAuthLogout = $method === 'POST' && ($path === '/v1/auth/logout' || $path === '/v1/farmer/auth/logout');

    if ($isAuthLogin && $result['status'] === 200 && isset($result['body']['token'])) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie('kk_session', (string) $result['body']['token'], [
            'expires' => time() + 86400,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $isHttps,
        ]);
    } elseif ($isAuthLogout && $result['status'] === 200) {
        setcookie('kk_session', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    if (isset($result['raw'])) {
        http_response_code($result['status']);
        header('Content-Type: ' . ($result['content_type'] ?? 'application/octet-stream'));
        if (!empty($result['filename'])) {
            header('Content-Disposition: attachment; filename="' . basename((string) $result['filename']) . '"');
        }
        echo $result['raw'];
        exit;
    }

    Http::json($result['status'], $result['body']);
} catch (AppException $e) {
    Http::error($e->code, $e->getMessage(), $e->status, $e->retryable, $requestId);
} catch (\Throwable $e) {
    error_log(sprintf('[%s] %s: %s in %s:%d', $requestId, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
    Http::error('internal_error', 'Unexpected server error', 500, true, $requestId);
}
