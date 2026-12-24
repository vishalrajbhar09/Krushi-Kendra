<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\AppException;
use KrushiKendra\Database;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Multi-brand supplier comparison, read-only purchase suggestions, Purchase Orders, and GRN verification.
 */
final class Procurement
{
    /**
     * Neutral comparison across all suppliers/brands for a product, ranked by lowest landed cost.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function compareSuppliers(PDO $pdo, ShopContext $ctx, string $productId): array
    {
        $stmt = $pdo->prepare(
            'SELECT q.quote_id, q.supplier_id, q.product_id, q.brand, q.unit_price, q.moq,
                    q.freight, q.delivery_days, q.scheme_note,
                    s.name AS supplier_name, s.is_company_depot, s.phone
             FROM supplier_quotes q
             JOIN suppliers s ON s.supplier_id = q.supplier_id AND s.shop_id = q.shop_id
             WHERE q.shop_id = ? AND q.product_id = ?'
        );
        $stmt->execute([$ctx->shopId, $productId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $row) {
            $unitPrice = (float) $row['unit_price'];
            $moq = max(1, (int) $row['moq']);
            $freight = (float) $row['freight'];
            $landedCost = round($unitPrice + ($freight / $moq), 2);

            $result[] = [
                'quote_id' => (string) $row['quote_id'],
                'supplier_id' => (string) $row['supplier_id'],
                'supplier_name' => (string) $row['supplier_name'],
                'is_company_depot' => ((int) $row['is_company_depot']) === 1,
                'product_id' => (string) $row['product_id'],
                'brand' => (string) $row['brand'],
                'unit_price' => $unitPrice,
                'moq' => $moq,
                'freight' => $freight,
                'landed_cost' => $landedCost,
                'delivery_days' => (int) $row['delivery_days'],
                'scheme_note' => (string) $row['scheme_note'],
            ];
        }

        usort($result, static function (array $a, array $b): int {
            $cmp = $a['landed_cost'] <=> $b['landed_cost'];
            return $cmp !== 0 ? $cmp : ($a['delivery_days'] <=> $b['delivery_days']);
        });

        return $result;
    }

    /**
     * Read-only smart purchase suggestions for low-stock products. Never creates or submits a PO.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function suggestPurchases(PDO $pdo, ShopContext $ctx): array
    {
        $stmt = $pdo->prepare(
            'SELECT p.product_id, p.name, p.sku, p.category, p.reorder_level, p.mrp,
                    COALESCE(b.stock_qty, 0) AS stock_qty
             FROM products p
             LEFT JOIN (
                 SELECT product_id,
                        SUM(CASE WHEN expiry_date > CURDATE() THEN qty_on_hand ELSE 0 END) AS stock_qty
                 FROM batches
                 WHERE shop_id = ?
                 GROUP BY product_id
             ) b ON b.product_id = p.product_id
             WHERE p.shop_id = ?
               AND COALESCE(b.stock_qty, 0) <= p.reorder_level
             ORDER BY COALESCE(b.stock_qty, 0) ASC, p.product_id ASC'
        );
        $stmt->execute([$ctx->shopId, $ctx->shopId]);
        $lowStock = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $suggestions = [];
        foreach ($lowStock as $row) {
            $productId = (string) $row['product_id'];
            $stockQty = (int) $row['stock_qty'];
            $reorderLevel = (int) $row['reorder_level'];
            $quotes = self::compareSuppliers($pdo, $ctx, $productId);
            $best = $quotes[0] ?? null;
            $moq = $best !== null ? (int) $best['moq'] : 10;
            $suggestedQty = max($moq, ($reorderLevel * 2) - $stockQty);

            $suggestions[] = [
                'product_id' => $productId,
                'product_name' => (string) $row['name'],
                'sku' => (string) $row['sku'],
                'category' => (string) $row['category'],
                'stock_qty' => $stockQty,
                'reorder_level' => $reorderLevel,
                'suggested_qty' => $suggestedQty,
                'best_supplier' => $best,
                'read_only' => true,
            ];
        }

        return $suggestions;
    }

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function createPo(PDO $pdo, ShopContext $ctx, array $req): array
    {
        $supplierId = trim((string) ($req['supplier_id'] ?? ''));
        $lines = $req['lines'] ?? [];
        $status = strtolower(trim((string) ($req['status'] ?? 'draft')));
        $notes = trim((string) ($req['notes'] ?? ''));

        if ($supplierId === '' || !is_array($lines) || $lines === []) {
            throw new AppException('invalid_po', 'supplier_id and at least one PO line are required', 422);
        }
        if (!in_array($status, ['draft', 'submitted', 'dispatched'], true)) {
            throw new AppException('invalid_po_status', 'Initial PO status must be draft, submitted, or dispatched', 422);
        }

        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $supplierId, $lines, $status, $notes): array {
            $supStmt = $tx->prepare('SELECT supplier_id, name FROM suppliers WHERE shop_id = ? AND supplier_id = ? LIMIT 1');
            $supStmt->execute([$ctx->shopId, $supplierId]);
            $supplier = $supStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($supplier)) {
                throw new AppException('supplier_not_found', "Supplier {$supplierId} not found", 404);
            }

            $prodStmt = $tx->prepare('SELECT product_id, mrp FROM products WHERE shop_id = ? AND product_id = ? LIMIT 1');
            $poId = 'po_' . bin2hex(random_bytes(8));
            $totalAmount = 0.0;
            $preparedLines = [];

            foreach ($lines as $line) {
                $productId = trim((string) ($line['product_id'] ?? ''));
                $qty = (int) ($line['ordered_qty'] ?? 0);
                if ($productId === '' || $qty <= 0) {
                    throw new AppException('invalid_po_line', 'Each PO line requires product_id and positive ordered_qty', 422);
                }

                $prodStmt->execute([$ctx->shopId, $productId]);
                $product = $prodStmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($product)) {
                    throw new AppException('product_not_found', "Product {$productId} not found", 404);
                }

                $unitPrice = round((float) ($line['unit_price'] ?? $product['mrp']), 2);
                $totalAmount = round($totalAmount + ($qty * $unitPrice), 2);
                $preparedLines[] = [
                    'po_line_id' => 'pol_' . bin2hex(random_bytes(8)),
                    'product_id' => $productId,
                    'ordered_qty' => $qty,
                    'unit_price' => $unitPrice,
                ];
            }

            $tx->prepare(
                'INSERT INTO purchase_orders (po_id, shop_id, supplier_id, status, total_amount, notes)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$poId, $ctx->shopId, $supplierId, $status, $totalAmount, $notes]);

            $lineInsert = $tx->prepare(
                'INSERT INTO po_lines (po_line_id, shop_id, po_id, product_id, ordered_qty, unit_price)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($preparedLines as $pl) {
                $lineInsert->execute([$pl['po_line_id'], $ctx->shopId, $poId, $pl['product_id'], $pl['ordered_qty'], $pl['unit_price']]);
            }

            return [
                'po_id' => $poId,
                'supplier_id' => $supplierId,
                'supplier_name' => (string) $supplier['name'],
                'status' => $status,
                'total_amount' => $totalAmount,
                'lines' => $preparedLines,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function updatePoStatus(PDO $pdo, ShopContext $ctx, string $poId, string $status): array
    {
        $status = strtolower(trim($status));
        if (!in_array($status, ['draft', 'submitted', 'dispatched'], true)) {
            throw new AppException('invalid_po_status', 'Allowed PO statuses: draft, submitted, dispatched', 422);
        }

        $stmt = $pdo->prepare('SELECT status FROM purchase_orders WHERE shop_id = ? AND po_id = ? LIMIT 1');
        $stmt->execute([$ctx->shopId, $poId]);
        $current = $stmt->fetchColumn();
        if ($current === false) {
            throw new AppException('po_not_found', "PO {$poId} not found", 404);
        }
        if ($current === 'received') {
            throw new AppException('po_already_received', 'Received PO status cannot be changed', 409);
        }

        $pdo->prepare('UPDATE purchase_orders SET status = ? WHERE shop_id = ? AND po_id = ?')
            ->execute([$status, $ctx->shopId, $poId]);

        return ['po_id' => $poId, 'status' => $status];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listPos(PDO $pdo, ShopContext $ctx): array
    {
        $stmt = $pdo->prepare(
            'SELECT po.po_id, po.supplier_id, po.status, po.total_amount, po.notes, po.created_at,
                    s.name AS supplier_name, s.is_company_depot
             FROM purchase_orders po
             JOIN suppliers s ON s.supplier_id = po.supplier_id AND s.shop_id = po.shop_id
             WHERE po.shop_id = ?
             ORDER BY po.created_at DESC, po.po_id DESC
             LIMIT 100'
        );
        $stmt->execute([$ctx->shopId]);
        $pos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $lineStmt = $pdo->prepare(
            'SELECT pl.po_line_id, pl.product_id, pl.ordered_qty, pl.unit_price, p.name AS product_name, p.mrp
             FROM po_lines pl
             JOIN products p ON p.product_id = pl.product_id AND p.shop_id = pl.shop_id
             WHERE pl.shop_id = ? AND pl.po_id = ?'
        );

        foreach ($pos as &$po) {
            $po['total_amount'] = (float) $po['total_amount'];
            $po['is_company_depot'] = ((int) $po['is_company_depot']) === 1;
            $lineStmt->execute([$ctx->shopId, $po['po_id']]);
            $po['lines'] = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($po);

        return $pos;
    }

    /**
     * Verifies batch_no, future expiry_date, and received_qty > 0 for every line before adding stock in one transaction.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function receiveGrn(PDO $pdo, ShopContext $ctx, array $req, ?string $idemKey = null): array
    {
        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $req, $idemKey): array {
            $requestHash = hash('sha256', json_encode($req, JSON_THROW_ON_ERROR));

            if ($idemKey !== null && $idemKey !== '') {
                $idemStmt = $tx->prepare(
                    'SELECT request_hash, response_json FROM idempotency_keys
                     WHERE shop_id = ? AND idempotency_key = ? AND expires_at > NOW() FOR UPDATE'
                );
                $idemStmt->execute([$ctx->shopId, $idemKey]);
                $existing = $idemStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($existing)) {
                    if (!hash_equals((string) $existing['request_hash'], $requestHash)) {
                        throw new AppException('idempotency_conflict', 'Idempotency-Key reused with different GRN body', 422);
                    }
                    return json_decode((string) $existing['response_json'], true, 512, JSON_THROW_ON_ERROR);
                }
            }

            $poId = trim((string) ($req['po_id'] ?? ''));
            $lines = $req['lines'] ?? [];
            if ($poId === '' || !is_array($lines) || $lines === []) {
                throw new AppException('invalid_grn_line', 'po_id and at least one GRN line are required', 422);
            }

            $poStmt = $tx->prepare('SELECT * FROM purchase_orders WHERE shop_id = ? AND po_id = ? FOR UPDATE');
            $poStmt->execute([$ctx->shopId, $poId]);
            $po = $poStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($po)) {
                throw new AppException('po_not_found', "PO {$poId} not found", 404);
            }
            if ((string) $po['status'] === 'received') {
                throw new AppException('po_already_received', "PO {$poId} has already been received", 409);
            }

            $poLinesStmt = $tx->prepare(
                'SELECT pl.product_id, pl.unit_price, p.mrp
                 FROM po_lines pl
                 JOIN products p ON p.product_id = pl.product_id AND p.shop_id = pl.shop_id
                 WHERE pl.shop_id = ? AND pl.po_id = ?'
            );
            $poLinesStmt->execute([$ctx->shopId, $poId]);
            $poProducts = [];
            foreach ($poLinesStmt->fetchAll(PDO::FETCH_ASSOC) as $pl) {
                $poProducts[(string) $pl['product_id']] = $pl;
            }

            $today = date('Y-m-d');
            $validated = [];
            $totalAmount = 0.0;

            foreach ($lines as $line) {
                $productId = trim((string) ($line['product_id'] ?? ''));
                $batchNo = trim((string) ($line['batch_no'] ?? ''));
                $expiryDate = trim((string) ($line['expiry_date'] ?? ''));
                $receivedQty = (int) ($line['received_qty'] ?? 0);

                if (
                    $productId === ''
                    || !isset($poProducts[$productId])
                    || $batchNo === ''
                    || !Inventory::isValidFutureDate($expiryDate, $today)
                    || $receivedQty <= 0
                ) {
                    throw new AppException(
                        'invalid_grn_line',
                        'Each GRN line requires PO product_id, non-empty batch_no, valid future expiry_date, and received_qty > 0',
                        422
                    );
                }

                $unitCost = round((float) ($line['unit_cost'] ?? $poProducts[$productId]['unit_price']), 2);
                $mrp = round((float) ($line['mrp'] ?? $poProducts[$productId]['mrp']), 2);
                $totalAmount = round($totalAmount + ($receivedQty * $unitCost), 2);

                $validated[] = [
                    'product_id' => $productId,
                    'batch_no' => $batchNo,
                    'expiry_date' => $expiryDate,
                    'received_qty' => $receivedQty,
                    'unit_cost' => $unitCost,
                    'mrp' => $mrp,
                ];
            }

            $grnId = 'grn_' . bin2hex(random_bytes(8));
            $tx->prepare(
                'INSERT INTO grns (grn_id, shop_id, po_id, supplier_id, total_amount)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$grnId, $ctx->shopId, $poId, $po['supplier_id'], $totalAmount]);

            $lineInsert = $tx->prepare(
                'INSERT INTO grn_lines (grn_line_id, shop_id, grn_id, product_id, batch_no, expiry_date, received_qty, unit_cost)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );

            foreach ($validated as $v) {
                $lineInsert->execute([
                    'grnl_' . bin2hex(random_bytes(8)),
                    $ctx->shopId,
                    $grnId,
                    $v['product_id'],
                    $v['batch_no'],
                    $v['expiry_date'],
                    $v['received_qty'],
                    $v['unit_cost'],
                ]);

                Inventory::upsertBatchAndMovement(
                    $tx,
                    $ctx,
                    $v['product_id'],
                    $v['batch_no'],
                    $v['expiry_date'],
                    $v['received_qty'],
                    $v['mrp'],
                    $v['unit_cost'],
                    'purchase',
                    'grn',
                    $grnId,
                    "GRN {$grnId} for PO {$poId}"
                );
            }

            $tx->prepare("UPDATE purchase_orders SET status = 'received' WHERE shop_id = ? AND po_id = ?")
                ->execute([$ctx->shopId, $poId]);

            $tx->prepare('UPDATE suppliers SET payable_balance = payable_balance + ? WHERE shop_id = ? AND supplier_id = ?')
                ->execute([$totalAmount, $ctx->shopId, $po['supplier_id']]);

            $tx->prepare(
                "INSERT INTO outbox_events (shop_id, event_type, payload_json, status)
                 VALUES (?, 'grn.received', ?, 'draft_ready')"
            )->execute([
                $ctx->shopId,
                json_encode([
                    'grn_id' => $grnId,
                    'po_id' => $poId,
                    'supplier_id' => $po['supplier_id'],
                    'total_amount' => $totalAmount,
                ], JSON_THROW_ON_ERROR),
            ]);

            $response = [
                'grn_id' => $grnId,
                'po_id' => $poId,
                'batches_added' => count($validated),
                'total_amount' => $totalAmount,
            ];

            if ($idemKey !== null && $idemKey !== '') {
                $tx->prepare(
                    'INSERT INTO idempotency_keys (shop_id, idempotency_key, request_hash, status_code, response_json, expires_at)
                     VALUES (?, ?, ?, 200, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))
                     ON DUPLICATE KEY UPDATE request_hash = VALUES(request_hash), response_json = VALUES(response_json), expires_at = VALUES(expires_at)'
                )->execute([$ctx->shopId, $idemKey, $requestHash, json_encode($response, JSON_THROW_ON_ERROR)]);
            }

            return $response;
        });
    }
}
