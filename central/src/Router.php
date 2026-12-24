<?php

declare(strict_types=1);

namespace KrushiKendra\Central;

use KrushiKendra\Central\Api\AuthController;
use KrushiKendra\Central\Api\CatalogController;
use KrushiKendra\Central\Api\IngestController;
use KrushiKendra\Central\Api\ReportController;
use PDO;

/**
 * Central front-controller router.
 */
final class Router
{
    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @param array<string, string> $cookies
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function dispatch(
        string $method,
        string $path,
        PDO $pdo,
        Config $cfg,
        array $body = [],
        array $headers = [],
        array $query = [],
        array $cookies = [],
    ): array {
        $method = strtoupper($method);
        $path = self::normalizePath($path);
        $headers = array_change_key_case($headers, CASE_LOWER);

        if ($method === 'GET' && $path === '/health') {
            return ['status' => 200, 'body' => ['status' => 'ok']];
        }

        if ($method === 'POST' && $path === '/api/auth/register-shop') {
            return ['status' => 200, 'body' => AuthController::registerShop($pdo, $body)];
        }

        if ($method === 'POST' && $path === '/api/sync/handshake') {
            return ['status' => 200, 'body' => IngestController::handshake($pdo, $body, $headers)];
        }

        if ($method === 'POST' && $path === '/api/orders/pool') {
            return ['status' => 501, 'body' => CatalogController::orderPoolStub()];
        }

        if ($method === 'POST' && $path === '/v1/auth/login') {
            return ['status' => 200, 'body' => AuthController::login($pdo, $cfg, $body)];
        }

        if ($method === 'GET' && $path === '/v1/auth/me') {
            $admin = Auth::verifyAdminToken($pdo, Auth::bearerFromHeaders($headers), $cfg);
            return ['status' => 200, 'body' => AuthController::me($pdo, $admin)];
        }

        if ($method === 'POST' && $path === '/v1/auth/demo-reset') {
            Auth::verifyAdminToken($pdo, Auth::bearerFromHeaders($headers), $cfg);
            return ['status' => 200, 'body' => AuthController::demoReset($pdo, $cfg)];
        }

        if ($method === 'GET' && str_starts_with($path, '/v1/')) {
            Auth::verifyAdminToken($pdo, Auth::bearerFromHeaders($headers), $cfg);
            if ($path === '/v1/dashboard/overview') {
                return ['status' => 200, 'body' => ReportController::overview($pdo)];
            }
            if ($path === '/v1/dashboard/sales-trend') {
                return ['status' => 200, 'body' => ReportController::salesTrend($pdo, $query)];
            }
            if ($path === '/v1/dashboard/shop-league') {
                return ['status' => 200, 'body' => ReportController::shopLeague($pdo)];
            }
            if ($path === '/v1/dashboard/category-share') {
                return ['status' => 200, 'body' => ReportController::categoryShare($pdo, $query)];
            }
            if ($path === '/v1/dashboard/brand-share') {
                return ['status' => 200, 'body' => ReportController::brandShare($pdo, $query)];
            }
            if ($path === '/v1/sync-health') {
                return ['status' => 200, 'body' => ReportController::syncHealth($pdo)];
            }
            if ($path === '/v1/conflicts') {
                return ['status' => 200, 'body' => ReportController::conflicts($pdo, $query)];
            }
            if ($path === '/v1/catalog/products') {
                return ['status' => 200, 'body' => CatalogController::products($pdo, $query)];
            }
            if ($path === '/v1/catalog/schemes') {
                return ['status' => 200, 'body' => CatalogController::schemes($pdo, $query)];
            }
            if ($path === '/v1/distributors') {
                return ['status' => 200, 'body' => CatalogController::distributors($pdo, $query)];
            }
        }

        throw new AppException('not_found', "Endpoint not found: {$method} {$path}", 404);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @param array<string, string> $cookies
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function handleForTest(
        string $method,
        string $path,
        PDO $pdo,
        Config $cfg,
        array $body = [],
        array $headers = [],
        array $query = [],
        array $cookies = [],
    ): array {
        try {
            return self::dispatch($method, $path, $pdo, $cfg, $body, $headers, $query, $cookies);
        } catch (AppException $e) {
            return [
                'status' => $e->status,
                'body' => Http::errorPayload($e->code, $e->getMessage(), $e->retryable),
            ];
        }
    }

    public static function normalizePath(string $rawUri): string
    {
        $path = (string) parse_url($rawUri, PHP_URL_PATH);
        $path = '/' . ltrim($path, '/');
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        return $path;
    }
}
