<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\AppException;
use KrushiKendra\Database;
use KrushiKendra\Http;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Inventory domain: FEFO batch allocation, near-expiry alerts, and FULLTEXT/barcode product search.
 */
final class Inventory
{
    /**
     * Allocates $qty units for $productId using FEFO (earliest unexpired expiry_date > $today).
     * Locks candidate rows with FOR UPDATE when invoked inside an active transaction.
     *
     * @return array<int, array{batch_id: string, batch_no: string, expiry_date: string, qty: int, purchase_rate: float}>
     */
    public static function allocateFefo(
        PDO $pdo,
        ShopContext $ctx,
        string $productId,
        int $qty,
        string $today,
    ): array {
        if ($qty <= 0) {
            throw new AppException('invalid_qty', 'Requested quantity must be positive', 422);
        }

        $sql = 'SELECT batch_id, batch_no, expiry_date, qty_on_hand, purchase_rate
                FROM batches
                WHERE shop_id = ? AND product_id = ? AND expiry_date > ? AND qty_on_hand > 0
                ORDER BY expiry_date ASC, received_at ASC, batch_id ASC';
        if ($pdo->inTransaction()) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$ctx->shopId, $productId, $today]);
        $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $remaining = $qty;
        $allocated = [];

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $available = (int) $batch['qty_on_hand'];
            if ($available <= 0) {
                continue;
            }
            $take = min($remaining, $available);
            $allocated[] = [
                'batch_id' => (string) $batch['batch_id'],
                'batch_no' => (string) $batch['batch_no'],
                'expiry_date' => (string) $batch['expiry_date'],
                'qty' => $take,
                'purchase_rate' => (float) $batch['purchase_rate'],
            ];
            $remaining -= $take;
        }

        if ($remaining > 0) {
            throw new AppException(
                'out_of_stock',
                "Insufficient unexpired stock for product {$productId}",
                422
            );
        }

        return $allocated;
    }

    /**
     * Keyset-paginated product search supporting FULLTEXT, barcode, SKU, and category filters.
     *
     * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public static function searchProducts(
        PDO $pdo,
        ShopContext $ctx,
        ?string $query,
        ?string $category,
        ?string $cursor,
        int $limit = 50,
    ): array {
        $limit = max(1, min(100, $limit));
        $params = [$ctx->shopId, $ctx->shopId];
        $where = ['p.shop_id = ?'];

        $trimmedCat = $category !== null ? trim($category) : '';
        if ($trimmedCat !== '' && strcasecmp($trimmedCat, 'All') !== 0) {
            $where[] = 'p.category = ?';
            $params[] = $trimmedCat;
        }

        $trimmedQuery = $query !== null ? trim($query) : '';
        if ($trimmedQuery !== '') {
            $ftQuery = self::buildBooleanFulltext($trimmedQuery);
            $like = '%' . $trimmedQuery . '%';
            if ($ftQuery !== '') {
                $where[] = '(MATCH(p.name, p.crop_tags) AGAINST (? IN BOOLEAN MODE) OR p.barcode = ? OR p.sku = ? OR p.name LIKE ?)';
                $params[] = $ftQuery;
                $params[] = $trimmedQuery;
                $params[] = $trimmedQuery;
                $params[] = $like;
            } else {
                $where[] = '(p.barcode = ? OR p.sku = ? OR p.name LIKE ? OR p.crop_tags LIKE ?)';
                $params[] = $trimmedQuery;
                $params[] = $trimmedQuery;
                $params[] = $like;
                $params[] = $like;
            }
        }

        if ($cursor !== null && $cursor !== '') {
            $decoded = base64_decode($cursor, true);
            if ($decoded !== false && $decoded !== '') {
                $where[] = 'p.product_id > ?';
                $params[] = $decoded;
            }
        }

        $sql = 'SELECT p.product_id, p.shop_id, p.name, p.brand, p.category, p.sku, p.barcode,
                       p.unit, p.gst_rate, p.mrp, p.sale_price, p.reorder_level, p.crop_tags, p.is_published,
                       COALESCE(b.stock_qty, 0) AS stock_qty,
                       COALESCE(b.expired_qty, 0) AS expired_qty,
                       b.nearest_expiry
                FROM products p
                LEFT JOIN (
                    SELECT product_id,
                           SUM(CASE WHEN expiry_date > CURDATE() THEN qty_on_hand ELSE 0 END) AS stock_qty,
                           SUM(CASE WHEN expiry_date <= CURDATE() THEN qty_on_hand ELSE 0 END) AS expired_qty,
                           MIN(CASE WHEN expiry_date > CURDATE() AND qty_on_hand > 0 THEN expiry_date ELSE NULL END) AS nearest_expiry
                    FROM batches
                    WHERE shop_id = ?
                    GROUP BY product_id
                ) b ON b.product_id = p.product_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY p.product_id ASC
                LIMIT ' . ($limit + 1);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['gst_rate'] = (float) $row['gst_rate'];
            $row['mrp'] = (float) $row['mrp'];
            $row['sale_price'] = (float) $row['sale_price'];
            $row['reorder_level'] = (int) $row['reorder_level'];
            $row['stock_qty'] = (int) $row['stock_qty'];
            $row['expired_qty'] = (int) $row['expired_qty'];
            $row['is_published'] = (bool) $row['is_published'];
        }
        unset($row);

        return Http::cursor($rows, $limit, 'product_id');
    }

    /**
     * Lists unexpired batches expiring within $days days (default 45) for FEFO priority alerts.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function nearExpiryBatches(
        PDO $pdo,
        ShopContext $ctx,
        int $days = 45,
        ?string $today = null,
    ): array {
        $todayDate = $today ?? date('Y-m-d');
        $cutoffDate = date('Y-m-d', strtotime("+{$days} days", strtotime($todayDate)));

        $stmt = $pdo->prepare(
            'SELECT b.batch_id, b.product_id, b.batch_no, b.expiry_date, b.qty_on_hand, b.mrp, b.purchase_rate,
                    p.name AS product_name, p.sku, p.category, p.unit,
                    DATEDIFF(b.expiry_date, ?) AS days_to_expiry
             FROM batches b
             JOIN products p ON p.product_id = b.product_id AND p.shop_id = b.shop_id
             WHERE b.shop_id = ?
               AND b.qty_on_hand > 0
               AND b.expiry_date > ?
               AND b.expiry_date <= ?
             ORDER BY b.expiry_date ASC, b.batch_id ASC'
        );
        $stmt->execute([$todayDate, $ctx->shopId, $todayDate, $cutoffDate]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['qty_on_hand'] = (int) $row['qty_on_hand'];
            $row['days_to_expiry'] = (int) $row['days_to_expiry'];
            $row['mrp'] = (float) $row['mrp'];
            $row['purchase_rate'] = (float) $row['purchase_rate'];
        }
        unset($row);

        return $rows;
    }

    /**
     * Lists batches for a shop (optionally filtered to one product or excluding expired).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listBatches(
        PDO $pdo,
        ShopContext $ctx,
        ?string $productId = null,
        bool $unexpiredOnly = false,
    ): array {
        $params = [$ctx->shopId];
        $where = ['b.shop_id = ?'];

        if ($productId !== null && $productId !== '') {
            $where[] = 'b.product_id = ?';
            $params[] = $productId;
        }
        if ($unexpiredOnly) {
            $where[] = 'b.expiry_date > CURDATE() AND b.qty_on_hand > 0';
        }

        $stmt = $pdo->prepare(
            'SELECT b.batch_id, b.product_id, b.batch_no, b.expiry_date, b.qty_on_hand, b.mrp, b.purchase_rate,
                    b.received_at, p.name AS product_name, p.sku, p.category, p.unit,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_to_expiry
             FROM batches b
             JOIN products p ON p.product_id = b.product_id AND p.shop_id = b.shop_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY b.expiry_date ASC, b.received_at ASC, b.batch_id ASC'
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['qty_on_hand'] = (int) $row['qty_on_hand'];
            $row['days_to_expiry'] = (int) $row['days_to_expiry'];
            $row['mrp'] = (float) $row['mrp'];
            $row['purchase_rate'] = (float) $row['purchase_rate'];
            $row['is_expired'] = $row['days_to_expiry'] <= 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * Records opening stock for an existing or new product in one InnoDB transaction.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function recordOpeningStock(PDO $pdo, ShopContext $ctx, array $req): array
    {
        $batchNo = trim((string) ($req['batch_no'] ?? ''));
        $expiryDate = trim((string) ($req['expiry_date'] ?? ''));
        $qty = (int) ($req['qty'] ?? 0);
        $mrp = max(0.0, round((float) ($req['mrp'] ?? 0), 2));
        $purchaseRate = max(0.0, round((float) ($req['purchase_rate'] ?? 0), 2));

        if ($batchNo === '' || !self::isValidFutureDate($expiryDate, date('Y-m-d')) || $qty <= 0) {
            throw new AppException('invalid_stock_entry', 'Valid batch_no, future expiry_date, and positive qty are required', 422);
        }

        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $req, $batchNo, $expiryDate, $qty, $mrp, $purchaseRate): array {
            $productId = trim((string) ($req['product_id'] ?? ''));
            if ($productId !== '') {
                $stmt = $tx->prepare('SELECT product_id FROM products WHERE shop_id = ? AND product_id = ? LIMIT 1');
                $stmt->execute([$ctx->shopId, $productId]);
                if ($stmt->fetchColumn() === false) {
                    throw new AppException('product_not_found', "Product {$productId} not found", 404);
                }
            } else {
                $productId = self::upsertProduct($tx, $ctx, [
                    'name' => trim((string) ($req['name'] ?? '')),
                    'brand' => trim((string) ($req['brand'] ?? '')),
                    'category' => trim((string) ($req['category'] ?? 'Fertilizers')),
                    'sku' => trim((string) ($req['sku'] ?? '')),
                    'barcode' => isset($req['barcode']) && trim((string) $req['barcode']) !== '' ? trim((string) $req['barcode']) : null,
                    'unit' => trim((string) ($req['unit'] ?? 'unit')) ?: 'unit',
                    'gst_rate' => (float) ($req['gst_rate'] ?? 0.05),
                    'mrp' => $mrp,
                    'sale_price' => (float) ($req['sale_price'] ?? $mrp),
                ]);
            }

            return self::upsertBatchAndMovement(
                $tx,
                $ctx,
                $productId,
                $batchNo,
                $expiryDate,
                $qty,
                $mrp,
                $purchaseRate,
                'opening',
                'opening',
                null,
                'Opening stock entry'
            );
        });
    }

    /**
     * Adjusts batch stock with mandatory written reason (>= 5 chars) and immutable audit_log row.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function adjustStock(PDO $pdo, ShopContext $ctx, array $req): array
    {
        $batchId = trim((string) ($req['batch_id'] ?? ''));
        $deltaQty = (int) ($req['delta_qty'] ?? 0);
        $reason = trim((string) ($req['reason'] ?? ''));

        if (mb_strlen($reason) < 5) {
            throw new AppException('reason_required', 'Adjustment reason must be at least 5 characters', 422);
        }
        if ($batchId === '' || $deltaQty === 0) {
            throw new AppException('invalid_adjustment', 'batch_id and non-zero delta_qty are required', 422);
        }

        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $batchId, $deltaQty, $reason): array {
            $stmt = $tx->prepare(
                'SELECT batch_id, product_id, batch_no, qty_on_hand
                 FROM batches WHERE shop_id = ? AND batch_id = ? FOR UPDATE'
            );
            $stmt->execute([$ctx->shopId, $batchId]);
            $batch = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($batch)) {
                throw new AppException('batch_not_found', "Batch {$batchId} not found", 404);
            }

            $newQty = (int) $batch['qty_on_hand'] + $deltaQty;
            if ($newQty < 0) {
                throw new AppException('negative_stock', 'Stock adjustment would result in negative batch quantity', 422);
            }

            $tx->prepare('UPDATE batches SET qty_on_hand = ? WHERE shop_id = ? AND batch_id = ?')
                ->execute([$newQty, $ctx->shopId, $batchId]);

            $tx->prepare(
                "INSERT INTO stock_movements (movement_id, shop_id, product_id, batch_id, type, qty_delta, ref_type, ref_id, reason)
                 VALUES (?, ?, ?, ?, 'adjustment', ?, 'adjustment', ?, ?)"
            )->execute([
                'mv_' . bin2hex(random_bytes(8)),
                $ctx->shopId,
                $batch['product_id'],
                $batchId,
                $deltaQty,
                $batchId,
                $reason,
            ]);

            $tx->prepare(
                "INSERT INTO audit_log (shop_id, actor_id, entity_type, entity_id, action, reason, meta_json)
                 VALUES (?, ?, 'batch', ?, 'adjustment', ?, ?)"
            )->execute([
                $ctx->shopId,
                $ctx->userId,
                $batchId,
                $reason,
                json_encode([
                    'batch_no' => $batch['batch_no'],
                    'before_qty' => (int) $batch['qty_on_hand'],
                    'delta_qty' => $deltaQty,
                    'after_qty' => $newQty,
                ], JSON_THROW_ON_ERROR),
            ]);

            return [
                'batch_id' => $batchId,
                'product_id' => (string) $batch['product_id'],
                'batch_no' => (string) $batch['batch_no'],
                'qty_on_hand' => $newQty,
                'delta_qty' => $deltaQty,
                'reason' => $reason,
            ];
        });
    }

    /**
     * Transactional all-or-nothing bulk CSV stock import (max 5 MB, 5,000 rows).
     *
     * @return array{inserted: int, failed_rows: array<int, array{line: int, error: string}>}
     */
    public static function importStockCsv(PDO $pdo, ShopContext $ctx, string $csv): array
    {
        if (strlen($csv) > 5 * 1024 * 1024) {
            throw new AppException('csv_too_large', 'CSV file exceeds 5 MB limit', 422);
        }

        $lines = preg_split('/\R/', trim($csv)) ?: [];
        if (count($lines) <= 1) {
            throw new AppException('empty_csv', 'CSV must include header and at least one data row', 422);
        }
        if (count($lines) - 1 > 5000) {
            throw new AppException('csv_too_large', 'CSV exceeds 5,000 row limit', 422);
        }

        $header = str_getcsv(array_shift($lines), ',', '"', '');
        $normalizedHeader = array_map(static fn ($h): string => strtolower(trim((string) $h)), $header);
        $expected = ['name', 'category', 'sku', 'barcode', 'gst_rate', 'batch_no', 'expiry_date', 'qty', 'mrp', 'purchase_rate'];
        if (array_slice($normalizedHeader, 0, count($expected)) !== $expected) {
            return [
                'inserted' => 0,
                'failed_rows' => [['line' => 1, 'error' => 'Header must be: ' . implode(',', $expected)]],
            ];
        }

        $today = date('Y-m-d');
        $parsedRows = [];
        $failedRows = [];

        foreach ($lines as $idx => $rawLine) {
            $lineNo = $idx + 2;
            if (trim($rawLine) === '') {
                continue;
            }
            $cols = str_getcsv($rawLine, ',', '"', '');
            if (count($cols) < 10) {
                $failedRows[] = ['line' => $lineNo, 'error' => 'Expected 10 columns'];
                continue;
            }

            [$name, $category, $sku, $barcode, $gstRaw, $batchNo, $expiryDate, $qtyRaw, $mrpRaw, $prRaw] = array_map(
                static fn ($v): string => trim((string) $v),
                array_slice($cols, 0, 10)
            );

            $errors = [];
            if ($name === '') {
                $errors[] = 'name required';
            }
            if ($category === '') {
                $errors[] = 'category required';
            }
            if ($sku === '') {
                $errors[] = 'sku required';
            }
            if ($batchNo === '') {
                $errors[] = 'batch_no required';
            }
            if (!is_numeric($gstRaw) || (float) $gstRaw < 0 || (float) $gstRaw > 0.28) {
                $errors[] = 'gst_rate must be between 0 and 0.28';
            }
            if (!self::isValidFutureDate($expiryDate, $today)) {
                $errors[] = 'expiry_date must be valid future YYYY-MM-DD';
            }
            if (filter_var($qtyRaw, FILTER_VALIDATE_INT) === false || (int) $qtyRaw <= 0) {
                $errors[] = 'qty must be a positive integer';
            }
            if (!is_numeric($mrpRaw) || (float) $mrpRaw < 0 || !is_numeric($prRaw) || (float) $prRaw < 0) {
                $errors[] = 'mrp and purchase_rate must be non-negative';
            }

            if ($errors !== []) {
                $failedRows[] = ['line' => $lineNo, 'error' => implode('; ', $errors)];
                continue;
            }

            $parsedRows[] = [
                'name' => $name,
                'category' => $category,
                'sku' => $sku,
                'barcode' => $barcode !== '' ? $barcode : null,
                'gst_rate' => round((float) $gstRaw, 4),
                'batch_no' => $batchNo,
                'expiry_date' => $expiryDate,
                'qty' => (int) $qtyRaw,
                'mrp' => round((float) $mrpRaw, 2),
                'purchase_rate' => round((float) $prRaw, 2),
            ];
        }

        if ($failedRows !== []) {
            return ['inserted' => 0, 'failed_rows' => $failedRows];
        }

        Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $parsedRows): void {
            foreach ($parsedRows as $row) {
                $productId = self::upsertProduct($tx, $ctx, [
                    'name' => $row['name'],
                    'brand' => '',
                    'category' => $row['category'],
                    'sku' => $row['sku'],
                    'barcode' => $row['barcode'],
                    'unit' => 'unit',
                    'gst_rate' => $row['gst_rate'],
                    'mrp' => $row['mrp'],
                    'sale_price' => $row['mrp'],
                ]);

                self::upsertBatchAndMovement(
                    $tx,
                    $ctx,
                    $productId,
                    $row['batch_no'],
                    $row['expiry_date'],
                    $row['qty'],
                    $row['mrp'],
                    $row['purchase_rate'],
                    'opening',
                    'csv_import',
                    null,
                    'Bulk CSV import'
                );
            }
        });

        return ['inserted' => count($parsedRows), 'failed_rows' => []];
    }

    public static function csvTemplate(): string
    {
        return "name,category,sku,barcode,gst_rate,batch_no,expiry_date,qty,mrp,purchase_rate\n"
            . "Urea 45 kg,Fertilizers,UREA45,8901000000011,0.05,B-204,2027-06-30,50,270.00,235.00\n";
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listMovements(PDO $pdo, ShopContext $ctx, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $pdo->prepare(
            'SELECT m.movement_id, m.product_id, m.batch_id, m.type, m.qty_delta, m.ref_type, m.ref_id,
                    m.reason, m.created_at, p.name AS product_name, b.batch_no
             FROM stock_movements m
             JOIN products p ON p.product_id = m.product_id AND p.shop_id = m.shop_id
             JOIN batches b ON b.batch_id = m.batch_id AND b.shop_id = m.shop_id
             WHERE m.shop_id = ?
             ORDER BY m.created_at DESC, m.movement_id DESC
             LIMIT ' . $limit
        );
        $stmt->execute([$ctx->shopId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['qty_delta'] = (int) $row['qty_delta'];
        }
        unset($row);
        return $rows;
    }

    /**
     * Upserts a batch by (shop_id, product_id, batch_no) and logs a stock movement.
     *
     * @return array<string, mixed>
     */
    public static function upsertBatchAndMovement(
        PDO $tx,
        ShopContext $ctx,
        string $productId,
        string $batchNo,
        string $expiryDate,
        int $qty,
        float $mrp,
        float $purchaseRate,
        string $type,
        string $refType,
        ?string $refId,
        string $reason,
    ): array {
        $stmt = $tx->prepare(
            'SELECT batch_id, qty_on_hand FROM batches
             WHERE shop_id = ? AND product_id = ? AND batch_no = ? FOR UPDATE'
        );
        $stmt->execute([$ctx->shopId, $productId, $batchNo]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($existing)) {
            $batchId = (string) $existing['batch_id'];
            $newQty = (int) $existing['qty_on_hand'] + $qty;
            $tx->prepare(
                'UPDATE batches SET qty_on_hand = ?, expiry_date = ?, mrp = ?, purchase_rate = ?
                 WHERE shop_id = ? AND batch_id = ?'
            )->execute([$newQty, $expiryDate, $mrp, $purchaseRate, $ctx->shopId, $batchId]);
        } else {
            $batchId = 'b_' . bin2hex(random_bytes(8));
            $newQty = $qty;
            $tx->prepare(
                'INSERT INTO batches (batch_id, shop_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$batchId, $ctx->shopId, $productId, $batchNo, $expiryDate, $qty, $mrp, $purchaseRate]);
        }

        $tx->prepare(
            'INSERT INTO stock_movements (movement_id, shop_id, product_id, batch_id, type, qty_delta, ref_type, ref_id, reason)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'mv_' . bin2hex(random_bytes(8)),
            $ctx->shopId,
            $productId,
            $batchId,
            $type,
            $qty,
            $refType,
            $refId,
            $reason,
        ]);

        return [
            'batch_id' => $batchId,
            'product_id' => $productId,
            'batch_no' => $batchNo,
            'expiry_date' => $expiryDate,
            'qty_on_hand' => $newQty,
        ];
    }

    /**
     * @param array<string, mixed> $p
     */
    private static function upsertProduct(PDO $tx, ShopContext $ctx, array $p): string
    {
        if (trim((string) $p['name']) === '' || trim((string) $p['sku']) === '') {
            throw new AppException('invalid_product', 'Product name and SKU are required', 422);
        }
        $stmt = $tx->prepare('SELECT product_id FROM products WHERE shop_id = ? AND sku = ? LIMIT 1');
        $stmt->execute([$ctx->shopId, $p['sku']]);
        $existingId = $stmt->fetchColumn();
        if (is_string($existingId) && $existingId !== '') {
            return $existingId;
        }

        $productId = 'p_' . bin2hex(random_bytes(8));
        $tx->prepare(
            'INSERT INTO products
             (product_id, shop_id, name, brand, category, sku, barcode, unit, gst_rate, mrp, sale_price, crop_tags)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $productId,
            $ctx->shopId,
            $p['name'],
            $p['brand'],
            $p['category'],
            $p['sku'],
            $p['barcode'],
            $p['unit'],
            $p['gst_rate'],
            $p['mrp'],
            $p['sale_price'],
            strtolower($p['name'] . ',' . $p['category']),
        ]);

        return $productId;
    }

    public static function isValidFutureDate(string $dateStr, string $today): bool
    {
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $dateStr);
        if ($dt === false || $dt->format('Y-m-d') !== $dateStr) {
            return false;
        }
        return $dateStr > $today;
    }

    private static function buildBooleanFulltext(string $raw): string
    {
        $words = preg_split('/\s+/', trim($raw)) ?: [];
        $tokens = [];
        foreach ($words as $word) {
            $clean = preg_replace('/[^\p{L}\p{N}_]/u', '', $word) ?? '';
            if (mb_strlen($clean) >= 3) {
                $tokens[] = '+' . $clean . '*';
            }
        }
        return implode(' ', $tokens);
    }
}
