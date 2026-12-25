<?php

declare(strict_types=1);

namespace KrushiKendra;

use KrushiKendra\Api\AuthController;
use KrushiKendra\Api\BillController;
use KrushiKendra\Api\FarmerController;
use KrushiKendra\Api\FarmerPortalController;
use KrushiKendra\Api\FutureController;
use KrushiKendra\Api\IntegrationController;
use KrushiKendra\Api\MiniStoreController;
use KrushiKendra\Api\ProductController;
use KrushiKendra\Api\PurchaseController;
use KrushiKendra\Api\ReportController;
use KrushiKendra\Api\StockController;
use KrushiKendra\Api\VoiceController;
use PDO;

/**
 * Lightweight front-controller router for /v1/* and reserved /api/* endpoints.
 */
final class Router
{
    /**
     * Dispatches an authenticated /v1/* request.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function dispatch(
        string $method,
        string $path,
        PDO $pdo,
        ShopContext $ctx,
        array $body = [],
        array $headers = [],
        array $query = [],
        ?Config $config = null,
    ): array {
        $method = strtoupper($method);
        $path = self::normalizePath($path);
        $headers = array_change_key_case($headers, CASE_LOWER);
        $cfg = $config ?? Config::fromEnv($_ENV + $_SERVER);

        $isFarmerRoute = str_starts_with($path, '/v1/farmer/');
        if ($ctx->role === 'farmer' && !$isFarmerRoute) {
            throw new AppException('forbidden', 'Farmer sessions cannot access retailer endpoints', 403);
        }
        if ($ctx->role !== 'farmer' && $isFarmerRoute) {
            throw new AppException('forbidden', 'Retailer sessions cannot access farmer portal endpoints', 403);
        }

        // Request-triggered lazy job drain (>=60s throttle, <=10 items / <=2s), never blocking bill creation.
        if (!($method === 'POST' && str_starts_with($path, '/v1/bills'))) {
            try {
                Jobs::drain($pdo, $ctx);
            } catch (\Throwable) {
                // Best-effort lazy drain never breaks interactive requests
            }
        }

        if ($method === 'GET' && $path === '/v1/auth/me') {
            return ['status' => 200, 'body' => AuthController::me($pdo, $ctx, $cfg)];
        }

        if ($method === 'GET' && $path === '/v1/farmer/me') {
            return ['status' => 200, 'body' => FarmerPortalController::me($pdo, $ctx)];
        }

        if ($method === 'GET' && $path === '/v1/farmer/dashboard') {
            return ['status' => 200, 'body' => FarmerPortalController::dashboard($pdo, $ctx)];
        }

        if ($method === 'GET' && $path === '/v1/farmer/bills') {
            return ['status' => 200, 'body' => FarmerPortalController::bills($pdo, $ctx, $query)];
        }

        if ($method === 'GET' && $path === '/v1/farmer/schemes') {
            return ['status' => 200, 'body' => FarmerPortalController::schemes($pdo, $ctx)];
        }

        if ($method === 'POST' && $path === '/v1/auth/demo-reset') {
            return ['status' => 200, 'body' => AuthController::demoReset($pdo, $ctx, $cfg)];
        }

        if ($method === 'GET' && $path === '/v1/products') {
            return ['status' => 200, 'body' => ProductController::index($pdo, $ctx, $query)];
        }

        if ($method === 'GET' && $path === '/v1/batches') {
            return ['status' => 200, 'body' => ProductController::batches($pdo, $ctx, $query)];
        }

        if ($method === 'POST' && $path === '/v1/stock/opening') {
            return ['status' => 200, 'body' => StockController::opening($pdo, $ctx, $body)];
        }

        if ($method === 'POST' && $path === '/v1/stock/adjust') {
            return ['status' => 200, 'body' => StockController::adjust($pdo, $ctx, $body)];
        }

        if ($method === 'POST' && $path === '/v1/stock/import-csv') {
            return StockController::importCsv($pdo, $ctx, $body);
        }

        if ($method === 'GET' && $path === '/v1/stock/template') {
            return ['status' => 200, 'body' => StockController::template()];
        }

        if ($method === 'GET' && $path === '/v1/stock/movements') {
            return ['status' => 200, 'body' => StockController::movements($pdo, $ctx, $query)];
        }

        if ($method === 'GET' && $path === '/v1/bills') {
            return ['status' => 200, 'body' => BillController::index($pdo, $ctx, $query)];
        }

        if ($method === 'POST' && $path === '/v1/bills') {
            return ['status' => 200, 'body' => BillController::create($pdo, $ctx, $body, $headers)];
        }

        if ($method === 'GET' && preg_match('#^/v1/bills/([^/]+)/print$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => BillController::printPayload($pdo, $ctx, $m[1])];
        }

        if ($method === 'GET' && preg_match('#^/v1/bills/([^/]+)/whatsapp-draft$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => VoiceController::billWhatsappDraft($pdo, $ctx, $m[1])];
        }

        if ($method === 'POST' && preg_match('#^/v1/bills/([^/]+)/return$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => BillController::returnBill($pdo, $ctx, $m[1], $body, $headers)];
        }

        if (($method === 'PUT' || $method === 'PATCH') && preg_match('#^/v1/bills/([^/]+)$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => BillController::edit($pdo, $ctx, $m[1], $body)];
        }

        if ($method === 'DELETE' && preg_match('#^/v1/bills/([^/]+)$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => BillController::delete($pdo, $ctx, $m[1])];
        }

        if ($method === 'GET' && $path === '/v1/farmers') {
            return ['status' => 200, 'body' => FarmerController::index($pdo, $ctx, $query)];
        }

        if ($method === 'POST' && $path === '/v1/farmers') {
            return ['status' => 201, 'body' => FarmerController::create($pdo, $ctx, $body)];
        }

        if ($method === 'GET' && preg_match('#^/v1/farmers/([^/]+)$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => FarmerController::show($pdo, $ctx, $m[1])];
        }

        if ($method === 'PATCH' && preg_match('#^/v1/farmers/([^/]+)$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => FarmerController::update($pdo, $ctx, $m[1], $body)];
        }

        if ($method === 'POST' && preg_match('#^/v1/udhaar/([^/]+)/repayment$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => FarmerController::repayment($pdo, $ctx, $m[1], $body)];
        }

        if ($method === 'POST' && preg_match('#^/v1/udhaar/([^/]+)/reminder$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => FarmerController::reminder($pdo, $ctx, $m[1], $body)];
        }

        if ($method === 'GET' && $path === '/v1/suppliers/compare') {
            return ['status' => 200, 'body' => PurchaseController::compare($pdo, $ctx, $query)];
        }

        if ($method === 'GET' && $path === '/v1/suggestions/purchase') {
            return ['status' => 200, 'body' => PurchaseController::suggestions($pdo, $ctx)];
        }

        if ($method === 'GET' && $path === '/v1/purchase-orders') {
            return ['status' => 200, 'body' => PurchaseController::listPos($pdo, $ctx)];
        }

        if ($method === 'POST' && $path === '/v1/purchase-orders') {
            return ['status' => 201, 'body' => PurchaseController::createPo($pdo, $ctx, $body)];
        }

        if ($method === 'PATCH' && preg_match('#^/v1/purchase-orders/([^/]+)$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => PurchaseController::updatePo($pdo, $ctx, $m[1], $body)];
        }

        if ($method === 'POST' && $path === '/v1/grn') {
            return ['status' => 200, 'body' => PurchaseController::receiveGrn($pdo, $ctx, $body, $headers)];
        }

        if ($method === 'GET' && $path === '/v1/outbox') {
            return ['status' => 200, 'body' => IntegrationController::outbox($pdo, $ctx)];
        }

        if ($method === 'POST' && $path === '/v1/outbox/ack') {
            return ['status' => 200, 'body' => IntegrationController::ack($pdo, $ctx, $body)];
        }

        if ($method === 'POST' && $path === '/v1/bills/replay') {
            return ['status' => 200, 'body' => IntegrationController::replayBill($pdo, $ctx, $body, $headers)];
        }

        if ($method === 'GET' && $path === '/v1/backup/status') {
            return ['status' => 200, 'body' => IntegrationController::backupStatus($pdo, $ctx)];
        }

        if (($method === 'GET' || $method === 'POST') && $path === '/v1/backup/export') {
            return IntegrationController::backupExport($pdo, $ctx, $body, $headers, $query);
        }

        if ($method === 'GET' && $path === '/v1/dashboard') {
            return ['status' => 200, 'body' => ReportController::dashboard($pdo, $ctx, $query)];
        }

        if ($method === 'GET' && $path === '/v1/alerts') {
            return ['status' => 200, 'body' => ReportController::alerts($pdo, $ctx)];
        }

        if ($method === 'GET' && $path === '/v1/reports') {
            return ['status' => 200, 'body' => ReportController::reports($pdo, $ctx, $query)];
        }

        if ($method === 'GET' && $path === '/v1/reports/export') {
            return ['status' => 200, 'body' => ReportController::exportCsv($pdo, $ctx, $query)];
        }

        if ($method === 'POST' && $path === '/v1/expenses') {
            return ['status' => 201, 'body' => ReportController::addExpense($pdo, $ctx, $body)];
        }

        if ($method === 'GET' && $path === '/v1/automations') {
            return ['status' => 200, 'body' => ReportController::automationsIndex($pdo, $ctx)];
        }

        if ($method === 'PATCH' && preg_match('#^/v1/automations/([^/]+)$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => ReportController::automationsToggle($pdo, $ctx, $m[1], $body)];
        }

        if ($method === 'POST' && $path === '/v1/automations/run') {
            return ['status' => 200, 'body' => ReportController::automationsRun($pdo, $ctx, $body)];
        }

        if ($method === 'POST' && $path === '/v1/assistant/query') {
            return ['status' => 200, 'body' => VoiceController::query($pdo, $ctx, $body)];
        }

        if ($method === 'GET' && $path === '/v1/mini-store/orders') {
            return ['status' => 200, 'body' => MiniStoreController::index($pdo, $ctx)];
        }

        if ($method === 'POST' && $path === '/v1/mini-store/orders') {
            return ['status' => 201, 'body' => MiniStoreController::create($pdo, $ctx, $body)];
        }

        if ($method === 'PATCH' && preg_match('#^/v1/mini-store/orders/([^/]+)$#', $path, $m) === 1) {
            return ['status' => 200, 'body' => MiniStoreController::update($pdo, $ctx, $m[1], $body)];
        }

        throw new AppException('not_found', "Endpoint not found: {$method} {$path}", 404);
    }

    /**
     * Full HTTP request handler including public auth routes and error envelope formatting.
     * Used directly by api.php and in-process PHPUnit tests.
     *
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
        Config $config,
        array $body = [],
        array $headers = [],
        array $query = [],
        array $cookies = [],
    ): array {
        $method = strtoupper($method);
        $path = self::normalizePath($path);
        $headers = array_change_key_case($headers, CASE_LOWER);

        try {
            if ($method === 'POST' && $path === '/api/auth/register-shop') {
                return FutureController::registerShop();
            }

            if ($method === 'POST' && $path === '/api/sync/handshake') {
                return FutureController::syncHandshake();
            }

            if ($method === 'POST' && $path === '/v1/auth/login') {
                return ['status' => 200, 'body' => AuthController::login($pdo, $config, $body)];
            }

            if ($method === 'POST' && $path === '/v1/auth/logout') {
                return ['status' => 200, 'body' => AuthController::logout()];
            }

            if ($method === 'POST' && $path === '/v1/farmer/auth/login') {
                return ['status' => 200, 'body' => FarmerPortalController::login($pdo, $config, $body)];
            }

            if ($method === 'POST' && $path === '/v1/farmer/auth/logout') {
                return ['status' => 200, 'body' => FarmerPortalController::logout()];
            }

            $ctx = ShopContext::fromRequest($pdo, $config, $headers, $cookies);
            return self::dispatch($method, $path, $pdo, $ctx, $body, $headers, $query, $config);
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
