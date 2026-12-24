<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\AppException;
use KrushiKendra\Domain\Procurement;
use KrushiKendra\Http;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Procurement endpoints: supplier comparison, read-only suggestions, POs, and GRN verification.
 */
final class PurchaseController
{
    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function compare(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $productId = trim((string) ($query['product_id'] ?? ''));
        if ($productId === '') {
            throw new AppException('product_id_required', 'product_id query parameter is required', 400);
        }
        return ['items' => Procurement::compareSuppliers($pdo, $ctx, $productId)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function suggestions(PDO $pdo, ShopContext $ctx): array
    {
        return ['items' => Procurement::suggestPurchases($pdo, $ctx)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function listPos(PDO $pdo, ShopContext $ctx): array
    {
        return ['items' => Procurement::listPos($pdo, $ctx)];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function createPo(PDO $pdo, ShopContext $ctx, array $body): array
    {
        return Procurement::createPo($pdo, $ctx, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function updatePo(PDO $pdo, ShopContext $ctx, string $poId, array $body): array
    {
        $status = (string) ($body['status'] ?? '');
        return Procurement::updatePoStatus($pdo, $ctx, $poId, $status);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public static function receiveGrn(PDO $pdo, ShopContext $ctx, array $body, array $headers): array
    {
        $idemKey = Http::requireIdempotencyKey($headers);
        return Procurement::receiveGrn($pdo, $ctx, $body, $idemKey);
    }
}
