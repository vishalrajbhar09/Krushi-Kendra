<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\AppException;
use KrushiKendra\Database;
use KrushiKendra\Http;
use KrushiKendra\PrintForms;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Atomic InnoDB GST billing engine: FEFO batch locks, expiry guard, Udhaar checks, idempotency, edits & returns.
 */
final class Billing
{
    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function create(PDO $pdo, ShopContext $ctx, array $req, ?string $idemKey = null): array
    {
        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $req, $idemKey): array {
            $requestHash = self::hashRequest($req);

            if ($idemKey !== null && $idemKey !== '') {
                $idemStmt = $tx->prepare(
                    'SELECT request_hash, response_json
                     FROM idempotency_keys
                     WHERE shop_id = ? AND idempotency_key = ? AND expires_at > NOW()
                     FOR UPDATE'
                );
                $idemStmt->execute([$ctx->shopId, $idemKey]);
                $existingKey = $idemStmt->fetch(PDO::FETCH_ASSOC);

                if (is_array($existingKey)) {
                    if (!hash_equals((string) $existingKey['request_hash'], $requestHash)) {
                        throw new AppException('idempotency_conflict', 'Idempotency-Key reused with different request body', 422);
                    }
                    return json_decode((string) $existingKey['response_json'], true, 512, JSON_THROW_ON_ERROR);
                }
            }

            $clientBillId = isset($req['client_bill_id']) && trim((string) $req['client_bill_id']) !== ''
                ? trim((string) $req['client_bill_id'])
                : null;

            if ($clientBillId !== null) {
                $dupStmt = $tx->prepare(
                    'SELECT bill_id, bill_no, total, gst_total, udhaar_amount, farmer_id
                     FROM bills
                     WHERE shop_id = ? AND client_bill_id = ?
                     FOR UPDATE'
                );
                $dupStmt->execute([$ctx->shopId, $clientBillId]);
                $dupBill = $dupStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($dupBill)) {
                    $response = self::buildCreateResponse($tx, $ctx, $dupBill);
                    self::saveIdempotencyKey($tx, $ctx, $idemKey, $requestHash, 200, $response);
                    return $response;
                }
            }

            $billId = 'bill_' . bin2hex(random_bytes(8));
            $billNo = isset($req['bill_no']) && trim((string) $req['bill_no']) !== ''
                ? trim((string) $req['bill_no'])
                : self::nextBillNo($tx, $ctx->shopId);
            $counterId = trim((string) ($req['counter_id'] ?? 'c1')) ?: 'c1';
            $farmerId = isset($req['farmer_id']) && trim((string) $req['farmer_id']) !== ''
                ? trim((string) $req['farmer_id'])
                : null;
            $offlineAt = isset($req['offline_created_at']) && trim((string) $req['offline_created_at']) !== ''
                ? date('Y-m-d H:i:s', strtotime((string) $req['offline_created_at']))
                : null;

            $tx->prepare(
                "INSERT INTO bills
                 (bill_id, shop_id, bill_no, client_bill_id, counter_id, farmer_id, status, offline_created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 'active', ?)"
            )->execute([$billId, $ctx->shopId, $billNo, $clientBillId, $counterId, $farmerId, $offlineAt]);

            $applied = self::applyLinesAndPayment($tx, $ctx, $billId, $billNo, $req, date('Y-m-d'));

            $lineStmt = $tx->prepare(
                'SELECT bi.qty, bi.rate, bi.gst_rate, bi.line_total, p.name AS product_name, p.category, p.brand
                 FROM bill_items bi
                 JOIN products p ON p.product_id = bi.product_id AND p.shop_id = bi.shop_id
                 WHERE bi.shop_id = ? AND bi.bill_id = ?
                 ORDER BY bi.item_id ASC'
            );
            $lineStmt->execute([$ctx->shopId, $billId]);
            $enrichedLines = [];
            foreach ($lineStmt->fetchAll(PDO::FETCH_ASSOC) as $li) {
                $enrichedLines[] = [
                    'product_name' => (string) $li['product_name'],
                    'category' => (string) $li['category'],
                    'brand' => (string) $li['brand'],
                    'qty' => (int) $li['qty'],
                    'rate' => (float) $li['rate'],
                    'gst_rate' => (float) $li['gst_rate'],
                    'amount' => (float) $li['line_total'],
                ];
            }

            $tx->prepare(
                'INSERT INTO outbox_events (shop_id, event_type, payload_json, status)
                 VALUES (?, ?, ?, ?)'
            )->execute([
                $ctx->shopId,
                'bill.created',
                json_encode([
                    'bill_id' => $billId,
                    'bill_no' => $billNo,
                    'total' => $applied['total'],
                    'gst_total' => $applied['gst_total'],
                    'farmer_id' => $farmerId,
                    'client_bill_id' => $clientBillId,
                    'billed_at' => date('Y-m-d H:i:s'),
                    'payment' => $applied['payment'],
                    'credit_snapshot' => $applied['credit_snapshot'],
                    'lines' => $enrichedLines,
                ], JSON_THROW_ON_ERROR),
                'draft_ready',
            ]);

            $response = [
                'bill_id' => $billId,
                'bill_no' => $billNo,
                'total' => $applied['total'],
                'gst_total' => $applied['gst_total'],
                'udhaar_added' => $applied['udhaar_added'],
                'remaining_credit_limit' => $applied['remaining_credit_limit'],
                'print_payload' => PrintForms::buildPayload($tx, $ctx, $billId),
            ];

            self::saveIdempotencyKey($tx, $ctx, $idemKey, $requestHash, 200, $response);

            return $response;
        });
    }

    /**
     * Edits an active bill atomically: reverses prior stock/Udhaar effects, then applies updated items/payment.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function edit(PDO $pdo, ShopContext $ctx, string $billId, array $req): array
    {
        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $billId, $req): array {
            $bill = self::lockActiveBill($tx, $ctx, $billId);
            $items = self::lockBillItems($tx, $ctx, $billId);

            self::reverseAllEffects($tx, $ctx, $bill, $items, 'bill_edit');
            $tx->prepare('DELETE FROM bill_items WHERE shop_id = ? AND bill_id = ?')
                ->execute([$ctx->shopId, $billId]);

            $farmerId = array_key_exists('farmer_id', $req)
                ? (($req['farmer_id'] !== null && trim((string) $req['farmer_id']) !== '') ? trim((string) $req['farmer_id']) : null)
                : ($bill['farmer_id'] !== null ? (string) $bill['farmer_id'] : null);

            $tx->prepare('UPDATE bills SET farmer_id = ? WHERE shop_id = ? AND bill_id = ?')
                ->execute([$farmerId, $ctx->shopId, $billId]);

            $reqWithFarmer = $req;
            $reqWithFarmer['farmer_id'] = $farmerId;

            $applied = self::applyLinesAndPayment($tx, $ctx, $billId, (string) $bill['bill_no'], $reqWithFarmer, date('Y-m-d'));

            return [
                'bill_id' => $billId,
                'bill_no' => (string) $bill['bill_no'],
                'total' => $applied['total'],
                'gst_total' => $applied['gst_total'],
                'udhaar_added' => $applied['udhaar_added'],
                'remaining_credit_limit' => $applied['remaining_credit_limit'],
                'print_payload' => PrintForms::buildPayload($tx, $ctx, $billId),
            ];
        });
    }

    /**
     * Soft-deletes an active bill while atomically restoring remaining stock and reversing Udhaar.
     *
     * @return array<string, mixed>
     */
    public static function delete(PDO $pdo, ShopContext $ctx, string $billId): array
    {
        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $billId): array {
            $bill = self::lockActiveBill($tx, $ctx, $billId);
            $items = self::lockBillItems($tx, $ctx, $billId);

            self::reverseAllEffects($tx, $ctx, $bill, $items, 'bill_delete');

            $tx->prepare("UPDATE bills SET status = 'deleted' WHERE shop_id = ? AND bill_id = ?")
                ->execute([$ctx->shopId, $billId]);

            return [
                'bill_id' => $billId,
                'bill_no' => (string) $bill['bill_no'],
                'status' => 'deleted',
            ];
        });
    }

    /**
     * Processes a full or partial bill return in one InnoDB transaction.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function returnBill(
        PDO $pdo,
        ShopContext $ctx,
        string $billId,
        array $req = [],
        ?string $idemKey = null,
    ): array {
        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $billId, $req, $idemKey): array {
            $requestHash = self::hashRequest(['bill_id' => $billId] + $req);
            if ($idemKey !== null && $idemKey !== '') {
                $idemStmt = $tx->prepare(
                    'SELECT request_hash, response_json FROM idempotency_keys
                     WHERE shop_id = ? AND idempotency_key = ? AND expires_at > NOW() FOR UPDATE'
                );
                $idemStmt->execute([$ctx->shopId, $idemKey]);
                $existingKey = $idemStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($existingKey)) {
                    if (!hash_equals((string) $existingKey['request_hash'], $requestHash)) {
                        throw new AppException('idempotency_conflict', 'Idempotency-Key reused with different return body', 422);
                    }
                    return json_decode((string) $existingKey['response_json'], true, 512, JSON_THROW_ON_ERROR);
                }
            }

            $bill = self::lockActiveBill($tx, $ctx, $billId);
            $items = self::lockBillItems($tx, $ctx, $billId);

            $requestedLines = $req['items'] ?? null;
            if (!is_array($requestedLines) || $requestedLines === []) {
                // Full return of all remaining item quantities
                self::reverseAllEffects($tx, $ctx, $bill, $items, 'bill_return');
                foreach ($items as $item) {
                    $tx->prepare('UPDATE bill_items SET returned_qty = qty WHERE shop_id = ? AND item_id = ?')
                        ->execute([$ctx->shopId, $item['item_id']]);
                }
                $tx->prepare("UPDATE bills SET status = 'returned' WHERE shop_id = ? AND bill_id = ?")
                    ->execute([$ctx->shopId, $billId]);

                $response = [
                    'bill_id' => $billId,
                    'bill_no' => (string) $bill['bill_no'],
                    'status' => 'returned',
                    'refunded_total' => (float) $bill['total'],
                ];
                self::saveIdempotencyKey($tx, $ctx, $idemKey, $requestHash, 200, $response);
                return $response;
            }

            // Partial return
            $refundTotal = 0.0;
            $itemsByKey = [];
            foreach ($items as $item) {
                $itemsByKey[(string) $item['item_id']] = $item;
            }

            foreach ($requestedLines as $rLine) {
                $qtyToReturn = (int) ($rLine['qty'] ?? 0);
                if ($qtyToReturn <= 0) {
                    throw new AppException('invalid_qty', 'Return quantity must be positive', 422);
                }

                $targetItem = null;
                if (!empty($rLine['item_id']) && isset($itemsByKey[(string) $rLine['item_id']])) {
                    $targetItem = $itemsByKey[(string) $rLine['item_id']];
                } elseif (!empty($rLine['product_id'])) {
                    foreach ($items as $candidate) {
                        if ($candidate['product_id'] === $rLine['product_id']
                            && (empty($rLine['batch_id']) || $candidate['batch_id'] === $rLine['batch_id'])) {
                            $targetItem = $candidate;
                            break;
                        }
                    }
                }

                if ($targetItem === null) {
                    throw new AppException('bill_item_not_found', 'Return item not found on bill', 404);
                }

                $returnable = (int) $targetItem['qty'] - (int) $targetItem['returned_qty'];
                if ($qtyToReturn > $returnable) {
                    throw new AppException('invalid_return_qty', 'Return quantity exceeds remaining billed quantity', 422);
                }

                $tx->prepare('SELECT batch_id FROM batches WHERE shop_id = ? AND batch_id = ? FOR UPDATE')
                    ->execute([$ctx->shopId, $targetItem['batch_id']]);
                $tx->prepare('UPDATE batches SET qty_on_hand = qty_on_hand + ? WHERE shop_id = ? AND batch_id = ?')
                    ->execute([$qtyToReturn, $ctx->shopId, $targetItem['batch_id']]);

                $tx->prepare('UPDATE bill_items SET returned_qty = returned_qty + ? WHERE shop_id = ? AND item_id = ?')
                    ->execute([$qtyToReturn, $ctx->shopId, $targetItem['item_id']]);

                $tx->prepare(
                    "INSERT INTO stock_movements (movement_id, shop_id, product_id, batch_id, type, qty_delta, ref_type, ref_id, reason)
                     VALUES (?, ?, ?, ?, 'return', ?, 'bill_return', ?, 'Partial bill return')"
                )->execute([
                    'mv_' . bin2hex(random_bytes(8)),
                    $ctx->shopId,
                    $targetItem['product_id'],
                    $targetItem['batch_id'],
                    $qtyToReturn,
                    $billId,
                ]);

                $perUnitTotal = ((float) $targetItem['line_total']) / max(1, (int) $targetItem['qty']);
                $refundTotal = round($refundTotal + ($perUnitTotal * $qtyToReturn), 2);
            }

            // Reverse Udhaar up to the refunded total if bill had Udhaar
            $udhaarAmt = (float) $bill['udhaar_amount'];
            if ($udhaarAmt > 0 && $bill['farmer_id'] !== null) {
                $reverseUdhaar = min($udhaarAmt, $refundTotal);
                Crm::applyLedgerDelta($tx, $ctx, (string) $bill['farmer_id'], -$reverseUdhaar, $billId, 'reversal', 'udhaar', 'Partial bill return');
            }

            $remStmt = $tx->prepare('SELECT COALESCE(SUM(qty - returned_qty), 0) FROM bill_items WHERE shop_id = ? AND bill_id = ?');
            $remStmt->execute([$ctx->shopId, $billId]);
            $remainingQty = (int) $remStmt->fetchColumn();

            $newStatus = $remainingQty === 0 ? 'returned' : 'active';
            if ($newStatus === 'returned') {
                $tx->prepare("UPDATE bills SET status = 'returned' WHERE shop_id = ? AND bill_id = ?")
                    ->execute([$ctx->shopId, $billId]);
            }

            $response = [
                'bill_id' => $billId,
                'bill_no' => (string) $bill['bill_no'],
                'status' => $newStatus,
                'refunded_total' => $refundTotal,
            ];
            self::saveIdempotencyKey($tx, $ctx, $idemKey, $requestHash, 200, $response);
            return $response;
        });
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public static function listBills(PDO $pdo, ShopContext $ctx, int $limit = 50, ?string $cursor = null): array
    {
        $limit = max(1, min(100, $limit));
        $params = [$ctx->shopId];
        $where = ['b.shop_id = ?'];
        if ($cursor !== null && $cursor !== '') {
            $decoded = base64_decode($cursor, true);
            if ($decoded !== false && $decoded !== '') {
                $where[] = 'b.bill_id < ?';
                $params[] = $decoded;
            }
        }

        $stmt = $pdo->prepare(
            'SELECT b.bill_id, b.bill_no, b.client_bill_id, b.counter_id, b.farmer_id, b.status,
                    b.subtotal, b.gst_total, b.total, b.cash_amount, b.upi_amount, b.card_amount, b.udhaar_amount,
                    b.created_at, f.name AS farmer_name
             FROM bills b
             LEFT JOIN farmers f ON f.farmer_id = b.farmer_id AND f.shop_id = b.shop_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY b.created_at DESC, b.bill_id DESC
             LIMIT ' . ($limit + 1)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['subtotal'] = (float) $row['subtotal'];
            $row['gst_total'] = (float) $row['gst_total'];
            $row['total'] = (float) $row['total'];
            $row['cash_amount'] = (float) $row['cash_amount'];
            $row['upi_amount'] = (float) $row['upi_amount'];
            $row['card_amount'] = (float) $row['card_amount'];
            $row['udhaar_amount'] = (float) $row['udhaar_amount'];
        }
        unset($row);

        return Http::cursor($rows, $limit, 'bill_id');
    }

    /**
     * @param array<string, mixed> $req
     * @return array{total: float, gst_total: float, udhaar_added: float, remaining_credit_limit: ?float}
     */
    private static function applyLinesAndPayment(
        PDO $tx,
        ShopContext $ctx,
        string $billId,
        string $billNo,
        array $req,
        string $today,
    ): array {
        $items = $req['items'] ?? [];
        if (!is_array($items) || $items === []) {
            throw new AppException('empty_bill', 'At least one line item is required', 422);
        }

        $subtotal = 0.0;
        $gstTotal = 0.0;
        $grandTotal = 0.0;

        $prodStmt = $tx->prepare(
            'SELECT product_id, name, gst_rate, sale_price FROM products WHERE shop_id = ? AND product_id = ? LIMIT 1'
        );
        $batchLockStmt = $tx->prepare(
            'SELECT batch_id, product_id, batch_no, expiry_date, qty_on_hand, purchase_rate
             FROM batches WHERE shop_id = ? AND batch_id = ? FOR UPDATE'
        );
        $deductStmt = $tx->prepare(
            'UPDATE batches SET qty_on_hand = qty_on_hand - ? WHERE shop_id = ? AND batch_id = ?'
        );
        $insertItemStmt = $tx->prepare(
            'INSERT INTO bill_items
             (item_id, shop_id, bill_id, product_id, batch_id, qty, returned_qty, rate, gst_rate, gst_amount, line_total, cost_rate)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?)'
        );
        $insertMvStmt = $tx->prepare(
            "INSERT INTO stock_movements (movement_id, shop_id, product_id, batch_id, type, qty_delta, ref_type, ref_id, reason)
             VALUES (?, ?, ?, ?, 'sale', ?, 'bill', ?, ?)"
        );

        foreach ($items as $line) {
            $productId = trim((string) ($line['product_id'] ?? ''));
            $qty = (int) ($line['qty'] ?? 0);
            if ($productId === '' || $qty <= 0) {
                throw new AppException('invalid_line', 'Each item must include valid product_id and positive qty', 422);
            }

            $prodStmt->execute([$ctx->shopId, $productId]);
            $product = $prodStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($product)) {
                throw new AppException('product_not_found', "Product {$productId} not found", 404);
            }

            $rate = isset($line['rate']) ? (float) $line['rate'] : (float) $product['sale_price'];
            $gstRate = isset($line['gst_rate']) ? (float) $line['gst_rate'] : (float) $product['gst_rate'];

            $allocations = [];
            if (!empty($line['batch_id'])) {
                $batchId = trim((string) $line['batch_id']);
                $batchLockStmt->execute([$ctx->shopId, $batchId]);
                $batch = $batchLockStmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($batch) || (string) $batch['product_id'] !== $productId) {
                    throw new AppException('batch_not_found', "Batch {$batchId} not found for product {$productId}", 404);
                }
                if ((string) $batch['expiry_date'] <= $today) {
                    throw new AppException('expired_batch', "Batch {$batch['batch_no']} is expired and blocked from billing", 422);
                }
                if ((int) $batch['qty_on_hand'] < $qty) {
                    throw new AppException('out_of_stock', "Insufficient stock in batch {$batch['batch_no']}", 422);
                }
                $allocations[] = [
                    'batch_id' => $batchId,
                    'qty' => $qty,
                    'purchase_rate' => (float) $batch['purchase_rate'],
                ];
            } else {
                $allocations = Inventory::allocateFefo($tx, $ctx, $productId, $qty, $today);
            }

            foreach ($allocations as $alloc) {
                $allocQty = (int) $alloc['qty'];
                $deductStmt->execute([$allocQty, $ctx->shopId, $alloc['batch_id']]);

                $lineSub = round($allocQty * $rate, 2);
                $lineGst = round($lineSub * $gstRate, 2);
                $lineTot = round($lineSub + $lineGst, 2);

                $subtotal = round($subtotal + $lineSub, 2);
                $gstTotal = round($gstTotal + $lineGst, 2);
                $grandTotal = round($grandTotal + $lineTot, 2);

                $insertItemStmt->execute([
                    'bi_' . bin2hex(random_bytes(8)),
                    $ctx->shopId,
                    $billId,
                    $productId,
                    $alloc['batch_id'],
                    $allocQty,
                    $rate,
                    $gstRate,
                    $lineGst,
                    $lineTot,
                    (float) $alloc['purchase_rate'],
                ]);

                $insertMvStmt->execute([
                    'mv_' . bin2hex(random_bytes(8)),
                    $ctx->shopId,
                    $productId,
                    $alloc['batch_id'],
                    -$allocQty,
                    $billId,
                    "POS Bill {$billNo}",
                ]);
            }
        }

        $payment = self::parsePayment($req['payment'] ?? null, $grandTotal);
        $udhaarAmount = $payment['udhaar'];
        $remainingLimit = null;
        $farmerId = isset($req['farmer_id']) && trim((string) $req['farmer_id']) !== ''
            ? trim((string) $req['farmer_id'])
            : null;

        $creditSnapshot = null;
        if ($farmerId !== null) {
            $snapStmt = $tx->prepare(
                'SELECT credit_limit, udhaar_balance FROM farmers WHERE shop_id = ? AND farmer_id = ? LIMIT 1'
            );
            $snapStmt->execute([$ctx->shopId, $farmerId]);
            $snapRow = $snapStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($snapRow)) {
                $creditSnapshot = [
                    'credit_limit' => (float) $snapRow['credit_limit'],
                    'udhaar_balance' => (float) $snapRow['udhaar_balance'],
                ];
            }
        }

        if ($udhaarAmount > 0) {
            if ($farmerId === null) {
                throw new AppException('farmer_required', 'Farmer selection is required for Udhaar payment', 422);
            }
            $remainingLimit = Crm::checkCreditLimit($tx, $ctx, $farmerId, $udhaarAmount);
            Crm::applyLedgerDelta($tx, $ctx, $farmerId, $udhaarAmount, $billId, 'charge', 'udhaar', "Bill {$billNo}");
        }

        $tx->prepare(
            'UPDATE bills
             SET subtotal = ?, gst_total = ?, total = ?,
                 cash_amount = ?, upi_amount = ?, upi_ref = ?, card_amount = ?, udhaar_amount = ?, payment_json = ?
             WHERE shop_id = ? AND bill_id = ?'
        )->execute([
            $subtotal,
            $gstTotal,
            $grandTotal,
            $payment['cash'],
            $payment['upi'],
            $payment['upi_ref'],
            $payment['card'],
            $udhaarAmount,
            json_encode($req['payment'] ?? ['mode' => 'cash', 'splits' => [['mode' => 'cash', 'amount' => $grandTotal]]], JSON_THROW_ON_ERROR),
            $ctx->shopId,
            $billId,
        ]);

        return [
            'total' => $grandTotal,
            'gst_total' => $gstTotal,
            'udhaar_added' => $udhaarAmount,
            'remaining_credit_limit' => $remainingLimit,
            'payment' => [
                'cash' => $payment['cash'],
                'upi' => $payment['upi'],
                'card' => $payment['card'],
                'udhaar' => $udhaarAmount,
            ],
            'credit_snapshot' => $creditSnapshot,
        ];
    }

    /**
     * @param array<string, mixed> $bill
     * @param array<int, array<string, mixed>> $items
     */
    private static function reverseAllEffects(
        PDO $tx,
        ShopContext $ctx,
        array $bill,
        array $items,
        string $refType,
    ): void {
        $lockBatchStmt = $tx->prepare('SELECT batch_id FROM batches WHERE shop_id = ? AND batch_id = ? FOR UPDATE');
        $restoreBatchStmt = $tx->prepare('UPDATE batches SET qty_on_hand = qty_on_hand + ? WHERE shop_id = ? AND batch_id = ?');
        $insertMvStmt = $tx->prepare(
            "INSERT INTO stock_movements (movement_id, shop_id, product_id, batch_id, type, qty_delta, ref_type, ref_id, reason)
             VALUES (?, ?, ?, ?, 'return', ?, ?, ?, ?)"
        );

        foreach ($items as $item) {
            $remaining = (int) $item['qty'] - (int) $item['returned_qty'];
            if ($remaining <= 0) {
                continue;
            }
            $lockBatchStmt->execute([$ctx->shopId, $item['batch_id']]);
            $restoreBatchStmt->execute([$remaining, $ctx->shopId, $item['batch_id']]);
            $insertMvStmt->execute([
                'mv_' . bin2hex(random_bytes(8)),
                $ctx->shopId,
                $item['product_id'],
                $item['batch_id'],
                $remaining,
                $refType,
                $bill['bill_id'],
                "Reverse {$bill['bill_no']} ({$refType})",
            ]);
        }

        $udhaarAmt = (float) $bill['udhaar_amount'];
        if ($udhaarAmt > 0 && $bill['farmer_id'] !== null) {
            Crm::applyLedgerDelta(
                $tx,
                $ctx,
                (string) $bill['farmer_id'],
                -$udhaarAmt,
                (string) $bill['bill_id'],
                'reversal',
                'udhaar',
                "Reversal {$bill['bill_no']} ({$refType})"
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function lockActiveBill(PDO $tx, ShopContext $ctx, string $billId): array
    {
        $stmt = $tx->prepare('SELECT * FROM bills WHERE shop_id = ? AND bill_id = ? FOR UPDATE');
        $stmt->execute([$ctx->shopId, $billId]);
        $bill = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($bill)) {
            throw new AppException('bill_not_found', "Bill {$billId} not found", 404);
        }
        if ((string) $bill['status'] !== 'active') {
            throw new AppException('bill_not_active', "Bill {$bill['bill_no']} is already {$bill['status']}", 409);
        }
        return $bill;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function lockBillItems(PDO $tx, ShopContext $ctx, string $billId): array
    {
        $stmt = $tx->prepare('SELECT * FROM bill_items WHERE shop_id = ? AND bill_id = ? FOR UPDATE');
        $stmt->execute([$ctx->shopId, $billId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param mixed $payment
     * @return array{cash: float, upi: float, upi_ref: ?string, card: float, udhaar: float}
     */
    private static function parsePayment(mixed $payment, float $grandTotal): array
    {
        if (!is_array($payment)) {
            return ['cash' => $grandTotal, 'upi' => 0.0, 'upi_ref' => null, 'card' => 0.0, 'udhaar' => 0.0];
        }

        $cash = 0.0;
        $upi = 0.0;
        $card = 0.0;
        $udhaar = 0.0;
        $upiRef = isset($payment['upi_ref']) ? trim((string) $payment['upi_ref']) : null;

        $splits = $payment['splits'] ?? null;
        if (is_array($splits) && $splits !== []) {
            foreach ($splits as $split) {
                $mode = strtolower(trim((string) ($split['mode'] ?? 'cash')));
                $amt = round((float) ($split['amount'] ?? 0), 2);
                if ($amt < 0) {
                    throw new AppException('invalid_payment', 'Split payment amount cannot be negative', 422);
                }
                match ($mode) {
                    'cash' => $cash = round($cash + $amt, 2),
                    'upi' => $upi = round($upi + $amt, 2),
                    'card' => $card = round($card + $amt, 2),
                    'udhaar' => $udhaar = round($udhaar + $amt, 2),
                    default => throw new AppException('invalid_payment', "Unsupported payment mode {$mode}", 422),
                };
                if ($mode === 'upi' && !empty($split['ref'])) {
                    $upiRef = trim((string) $split['ref']);
                }
            }
            $sum = round($cash + $upi + $card + $udhaar, 2);
            if (abs($sum - $grandTotal) > 0.05) {
                throw new AppException(
                    'payment_mismatch',
                    sprintf('Payment splits (%.2f) do not match bill total (%.2f)', $sum, $grandTotal),
                    422
                );
            }
            return ['cash' => $cash, 'upi' => $upi, 'upi_ref' => $upiRef ?: null, 'card' => $card, 'udhaar' => $udhaar];
        }

        $mode = strtolower(trim((string) ($payment['mode'] ?? 'cash')));
        return match ($mode) {
            'cash' => ['cash' => $grandTotal, 'upi' => 0.0, 'upi_ref' => null, 'card' => 0.0, 'udhaar' => 0.0],
            'upi' => ['cash' => 0.0, 'upi' => $grandTotal, 'upi_ref' => $upiRef ?: null, 'card' => 0.0, 'udhaar' => 0.0],
            'card' => ['cash' => 0.0, 'upi' => 0.0, 'upi_ref' => null, 'card' => $grandTotal, 'udhaar' => 0.0],
            'udhaar' => ['cash' => 0.0, 'upi' => 0.0, 'upi_ref' => null, 'card' => 0.0, 'udhaar' => $grandTotal],
            default => throw new AppException('invalid_payment', "Unsupported payment mode {$mode}", 422),
        };
    }

    /**
     * @param array<string, mixed> $bill
     * @return array<string, mixed>
     */
    private static function buildCreateResponse(PDO $tx, ShopContext $ctx, array $bill): array
    {
        $remainingLimit = null;
        if ($bill['farmer_id'] !== null) {
            $stmt = $tx->prepare('SELECT credit_limit, udhaar_balance FROM farmers WHERE shop_id = ? AND farmer_id = ? LIMIT 1');
            $stmt->execute([$ctx->shopId, $bill['farmer_id']]);
            $f = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($f)) {
                $remainingLimit = max(0.0, round((float) $f['credit_limit'] - (float) $f['udhaar_balance'], 2));
            }
        }

        return [
            'bill_id' => (string) $bill['bill_id'],
            'bill_no' => (string) $bill['bill_no'],
            'total' => (float) $bill['total'],
            'gst_total' => (float) $bill['gst_total'],
            'udhaar_added' => (float) $bill['udhaar_amount'],
            'remaining_credit_limit' => $remainingLimit,
            'print_payload' => PrintForms::buildPayload($tx, $ctx, (string) $bill['bill_id']),
        ];
    }

    private static function nextBillNo(PDO $tx, string $shopId): string
    {
        $stmt = $tx->prepare('SELECT COUNT(*) FROM bills WHERE shop_id = ?');
        $stmt->execute([$shopId]);
        $seq = (int) $stmt->fetchColumn() + 1;
        return sprintf('KK-%s-%06d', date('Y'), $seq);
    }

    /**
     * @param array<string, mixed> $req
     */
    private static function hashRequest(array $req): string
    {
        return hash('sha256', json_encode($req, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $response
     */
    private static function saveIdempotencyKey(
        PDO $tx,
        ShopContext $ctx,
        ?string $idemKey,
        string $requestHash,
        int $statusCode,
        array $response,
    ): void {
        if ($idemKey === null || $idemKey === '') {
            return;
        }
        $tx->prepare(
            'INSERT INTO idempotency_keys (shop_id, idempotency_key, request_hash, status_code, response_json, expires_at)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))
             ON DUPLICATE KEY UPDATE
               request_hash = VALUES(request_hash),
               status_code = VALUES(status_code),
               response_json = VALUES(response_json),
               expires_at = VALUES(expires_at)'
        )->execute([
            $ctx->shopId,
            $idemKey,
            $requestHash,
            $statusCode,
            json_encode($response, JSON_THROW_ON_ERROR),
        ]);
    }
}
