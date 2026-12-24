<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\Domain\Billing;
use KrushiKendra\Http;
use KrushiKendra\PrintForms;
use KrushiKendra\ShopContext;
use PDO;

/**
 * POS billing, edit, delete, return, and print payload endpoints (/v1/bills*).
 */
final class BillController
{
    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function index(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $limit = isset($query['limit']) ? (int) $query['limit'] : 50;
        $cursor = isset($query['cursor']) ? (string) $query['cursor'] : null;
        return Billing::listBills($pdo, $ctx, $limit, $cursor);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public static function create(PDO $pdo, ShopContext $ctx, array $body, array $headers): array
    {
        $idemKey = Http::requireIdempotencyKey($headers);
        return Billing::create($pdo, $ctx, $body, $idemKey);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function edit(PDO $pdo, ShopContext $ctx, string $billId, array $body): array
    {
        return Billing::edit($pdo, $ctx, $billId, $body);
    }

    /**
     * @return array<string, mixed>
     */
    public static function delete(PDO $pdo, ShopContext $ctx, string $billId): array
    {
        return Billing::delete($pdo, $ctx, $billId);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public static function returnBill(PDO $pdo, ShopContext $ctx, string $billId, array $body, array $headers): array
    {
        $idemKey = Http::requireIdempotencyKey($headers);
        return Billing::returnBill($pdo, $ctx, $billId, $body, $idemKey);
    }

    /**
     * @return array<string, mixed>
     */
    public static function printPayload(PDO $pdo, ShopContext $ctx, string $billId): array
    {
        return PrintForms::buildPayload($pdo, $ctx, $billId);
    }
}
