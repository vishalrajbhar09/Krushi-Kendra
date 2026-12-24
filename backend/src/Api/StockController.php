<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\Domain\Inventory;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Stock entry, mandatory-reason adjustments, bulk CSV import, and movements endpoints.
 */
final class StockController
{
    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function opening(PDO $pdo, ShopContext $ctx, array $body): array
    {
        return Inventory::recordOpeningStock($pdo, $ctx, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function adjust(PDO $pdo, ShopContext $ctx, array $body): array
    {
        return Inventory::adjustStock($pdo, $ctx, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function importCsv(PDO $pdo, ShopContext $ctx, array $body): array
    {
        $csv = (string) ($body['csv'] ?? '');
        $res = Inventory::importStockCsv($pdo, $ctx, $csv);
        return [
            'status' => $res['failed_rows'] === [] ? 200 : 422,
            'body' => $res,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function template(): array
    {
        return [
            'filename' => 'stock-import-template.csv',
            'csv' => Inventory::csvTemplate(),
        ];
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function movements(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $limit = isset($query['limit']) ? (int) $query['limit'] : 50;
        return ['items' => Inventory::listMovements($pdo, $ctx, $limit)];
    }
}
