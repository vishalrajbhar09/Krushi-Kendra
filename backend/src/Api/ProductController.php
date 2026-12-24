<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\Domain\Inventory;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Product catalog and batch lookup endpoints (/v1/products, /v1/batches).
 */
final class ProductController
{
    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function index(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $q = isset($query['q']) ? (string) $query['q'] : null;
        $category = isset($query['category']) ? (string) $query['category'] : null;
        $cursor = isset($query['cursor']) ? (string) $query['cursor'] : null;
        $limit = isset($query['limit']) ? (int) $query['limit'] : 50;

        return Inventory::searchProducts($pdo, $ctx, $q, $category, $cursor, $limit);
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function batches(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $productId = isset($query['product_id']) ? (string) $query['product_id'] : null;
        $unexpiredOnly = (($query['unexpired'] ?? '') === '1' || ($query['unexpired'] ?? '') === 'true');

        return [
            'items' => Inventory::listBatches($pdo, $ctx, $productId, $unexpiredOnly),
        ];
    }
}
