<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\Domain\MiniStore;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Digital Mini-Store orders and 7-step fulfilment endpoints.
 */
final class MiniStoreController
{
    /**
     * @return array<string, mixed>
     */
    public static function index(PDO $pdo, ShopContext $ctx): array
    {
        return ['items' => MiniStore::listOrders($pdo, $ctx)];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function create(PDO $pdo, ShopContext $ctx, array $body): array
    {
        return MiniStore::createOrder($pdo, $ctx, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function update(PDO $pdo, ShopContext $ctx, string $orderId, array $body): array
    {
        return MiniStore::advanceStep($pdo, $ctx, $orderId, $body);
    }
}
