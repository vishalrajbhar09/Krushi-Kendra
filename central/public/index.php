<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use KrushiKendra\Central\AppException;
use KrushiKendra\Central\Bootstrap;
use KrushiKendra\Central\Config;
use KrushiKendra\Central\Database;
use KrushiKendra\Central\Http;
use KrushiKendra\Central\Router;

date_default_timezone_set('Asia/Kolkata');

$allowedOrigins = [
    'http://localhost:5173',
    'http://localhost:8080',
    'http://127.0.0.1:5173',
    'http://127.0.0.1:8080',
    'http://localhost:5174',
    'http://127.0.0.1:5174',
];

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$origin}");
    header('Vary: Origin');
}
header('Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key');
header('Access-Control-Allow-Methods: GET, POST, PATCH, OPTIONS');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$requestId = Http::requestId();

try {
    $config = Config::fromEnv($_ENV + $_SERVER);
    $pdo = (new Database($config))->pdo();

    $path = Router::normalizePath((string) ($_SERVER['REQUEST_URI'] ?? '/'));
    $headers = Http::requestHeaders();
    $query = $_GET;
    $body = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? Http::readJsonBody() : [];

    try {
        $result = Router::handleForTest($method, $path, $pdo, $config, $body, $headers, $query, $_COOKIE);
    } catch (\PDOException $pdoEx) {
        if ($pdoEx->getCode() === '42S02') {
            Bootstrap::migrate($pdo);
            Bootstrap::seedDemo($pdo);
            $result = Router::handleForTest($method, $path, $pdo, $config, $body, $headers, $query, $_COOKIE);
        } else {
            throw $pdoEx;
        }
    }

    Http::json($result['status'], $result['body']);
} catch (AppException $e) {
    Http::error($e->code, $e->getMessage(), $e->status, $e->retryable, $requestId);
} catch (\Throwable $e) {
    error_log(sprintf('[%s] %s: %s in %s:%d', $requestId, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
    Http::error('internal_error', 'Unexpected central server error', 500, true, $requestId);
}
