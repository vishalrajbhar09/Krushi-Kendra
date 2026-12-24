<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\AppException;
use KrushiKendra\Database;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Digital Mini-Store order intake and owner-confirmed 7-step fulfilment workflow.
 */
final class MiniStore
{
    public const array STEPS = [
        1 => 'Order Received',
        2 => 'Review',
        3 => 'Accepted',
        4 => 'Prepared',
        5 => 'Packed',
        6 => 'Handover',
        7 => 'Completed',
    ];

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listOrders(PDO $pdo, ShopContext $ctx): array
    {
        $stmt = $pdo->prepare(
            'SELECT order_id, farmer_id, farmer_name, farmer_mobile, items_json, total_amount, step, step_label, created_at, updated_at
             FROM mini_store_orders
             WHERE shop_id = ?
             ORDER BY created_at DESC, order_id DESC
             LIMIT 100'
        );
        $stmt->execute([$ctx->shopId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['step'] = (int) $row['step'];
            $row['total_amount'] = (float) $row['total_amount'];
            $row['items'] = json_decode((string) $row['items_json'], true) ?: [];
            unset($row['items_json']);
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function createOrder(PDO $pdo, ShopContext $ctx, array $req): array
    {
        $farmerName = trim((string) ($req['farmer_name'] ?? ''));
        $farmerMobile = trim((string) ($req['farmer_mobile'] ?? ''));
        $farmerId = isset($req['farmer_id']) && trim((string) $req['farmer_id']) !== '' ? trim((string) $req['farmer_id']) : null;
        $items = $req['items'] ?? [];

        if ($farmerName === '' || !is_array($items) || $items === []) {
            throw new AppException('invalid_order', 'farmer_name and at least one item are required', 422);
        }

        $total = 0.0;
        foreach ($items as $item) {
            $qty = max(1, (int) ($item['qty'] ?? 1));
            $price = max(0.0, (float) ($item['price'] ?? 0));
            $total = round($total + ($qty * $price), 2);
        }

        $orderId = 'ms_' . bin2hex(random_bytes(6));
        $step = 1;
        $stepLabel = self::STEPS[$step];

        return Database::runTransaction($pdo, static function (PDO $tx) use ($ctx, $orderId, $farmerId, $farmerName, $farmerMobile, $items, $total, $step, $stepLabel): array {
            $tx->prepare(
                'INSERT INTO mini_store_orders (order_id, shop_id, farmer_id, farmer_name, farmer_mobile, items_json, total_amount, step, step_label)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $orderId,
                $ctx->shopId,
                $farmerId,
                $farmerName,
                $farmerMobile,
                json_encode($items, JSON_THROW_ON_ERROR),
                $total,
                $step,
                $stepLabel,
            ]);

            $tx->prepare(
                "INSERT INTO outbox_events (shop_id, event_type, payload_json, status)
                 VALUES (?, 'mini_store.order', ?, 'pending')"
            )->execute([
                $ctx->shopId,
                json_encode([
                    'order_id' => $orderId,
                    'step' => $step,
                    'step_label' => $stepLabel,
                    'total_amount' => $total,
                    'farmer_name' => $farmerName,
                    'at' => date('Y-m-d H:i:s'),
                ], JSON_THROW_ON_ERROR),
            ]);

            return [
                'order_id' => $orderId,
                'farmer_id' => $farmerId,
                'farmer_name' => $farmerName,
                'farmer_mobile' => $farmerMobile,
                'items' => $items,
                'total_amount' => $total,
                'step' => $step,
                'step_label' => $stepLabel,
            ];
        });
    }

    /**
     * Owner-confirmed progression through steps 1..7; never auto-advances.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function advanceStep(PDO $pdo, ShopContext $ctx, string $orderId, array $req = []): array
    {
        return Database::runTransaction($pdo, static function (PDO $tx) use ($ctx, $orderId, $req): array {
            $stmt = $tx->prepare(
                'SELECT order_id, farmer_name, farmer_mobile, items_json, total_amount, step, step_label
                 FROM mini_store_orders WHERE shop_id = ? AND order_id = ? FOR UPDATE'
            );
            $stmt->execute([$ctx->shopId, $orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new AppException('order_not_found', "Mini-Store order {$orderId} not found", 404);
            }

            $current = (int) $row['step'];
            if ($current >= 7) {
                throw new AppException('order_completed', 'Order is already completed', 422);
            }

            $target = isset($req['step']) ? (int) $req['step'] : ($current + 1);
            if ($target !== $current + 1) {
                throw new AppException('invalid_step', 'Order step must advance sequentially one step at a time', 422);
            }

            $label = self::STEPS[$target];
            $tx->prepare('UPDATE mini_store_orders SET step = ?, step_label = ? WHERE shop_id = ? AND order_id = ?')
                ->execute([$target, $label, $ctx->shopId, $orderId]);

            $totalAmount = (float) $row['total_amount'];
            $farmerName = (string) $row['farmer_name'];

            $tx->prepare(
                "INSERT INTO outbox_events (shop_id, event_type, payload_json, status)
                 VALUES (?, 'mini_store.order', ?, 'pending')"
            )->execute([
                $ctx->shopId,
                json_encode([
                    'order_id' => $orderId,
                    'step' => $target,
                    'step_label' => $label,
                    'total_amount' => $totalAmount,
                    'farmer_name' => $farmerName,
                    'at' => date('Y-m-d H:i:s'),
                ], JSON_THROW_ON_ERROR),
            ]);

            return [
                'order_id' => $orderId,
                'farmer_name' => $farmerName,
                'farmer_mobile' => (string) $row['farmer_mobile'],
                'items' => json_decode((string) $row['items_json'], true) ?: [],
                'total_amount' => $totalAmount,
                'step' => $target,
                'step_label' => $label,
            ];
        });
    }
}
