<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\AppException;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Dashboard KPIs, grouped operational alerts, P&L financial reports, expenses, and CSV export.
 */
final class Reports
{
    /**
     * @return array<string, mixed>
     */
    public static function dashboard(PDO $pdo, ShopContext $ctx, string $date): array
    {
        $salesStmt = $pdo->prepare(
            "SELECT COUNT(*) AS bill_count,
                    COALESCE(SUM(total), 0) AS total_sales,
                    COALESCE(SUM(cash_amount), 0) AS cash_total,
                    COALESCE(SUM(upi_amount), 0) AS upi_total,
                    COALESCE(SUM(card_amount), 0) AS card_total,
                    COALESCE(SUM(udhaar_amount), 0) AS udhaar_total
             FROM bills
             WHERE shop_id = ? AND status != 'deleted' AND DATE(created_at) = ?"
        );
        $salesStmt->execute([$ctx->shopId, $date]);
        $sales = $salesStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $alerts = self::alerts($pdo, $ctx);

        $udhaarStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(udhaar_balance), 0) AS total_udhaar,
                    SUM(CASE WHEN credit_hold = 1 THEN 1 ELSE 0 END) AS hold_count
             FROM farmers WHERE shop_id = ?'
        );
        $udhaarStmt->execute([$ctx->shopId]);
        $udhaar = $udhaarStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $monthStart = substr($date, 0, 7) . '-01';
        $monthEnd = date('Y-m-t', strtotime($date));
        $catStmt = $pdo->prepare(
            "SELECT p.category,
                    COALESCE(SUM(ROUND(bi.line_total * (bi.qty - bi.returned_qty) / GREATEST(1, bi.qty), 2)), 0) AS sales_total
             FROM bill_items bi
             JOIN bills b ON b.bill_id = bi.bill_id AND b.shop_id = bi.shop_id
             JOIN products p ON p.product_id = bi.product_id AND p.shop_id = bi.shop_id
             WHERE bi.shop_id = ? AND b.status != 'deleted' AND DATE(b.created_at) BETWEEN ? AND ?
             GROUP BY p.category
             ORDER BY sales_total DESC"
        );
        $catStmt->execute([$ctx->shopId, $monthStart, $monthEnd]);
        $catShare = $catStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($catShare as &$c) {
            $c['sales_total'] = (float) $c['sales_total'];
        }
        unset($c);

        $expCount = count($alerts['expired_batches']);
        $nearCount = count($alerts['near_expiry_batches']);

        return [
            'date' => $date,
            'today_sales' => (float) ($sales['total_sales'] ?? 0),
            'today_bills' => (int) ($sales['bill_count'] ?? 0),
            'cash_total' => (float) ($sales['cash_total'] ?? 0),
            'upi_total' => (float) ($sales['upi_total'] ?? 0),
            'card_total' => (float) ($sales['card_total'] ?? 0),
            'udhaar_total' => (float) ($sales['udhaar_total'] ?? 0),
            'expired_count' => $expCount,
            'near_expiry_count' => $nearCount,
            'expiry_alerts_count' => $expCount + $nearCount,
            'outstanding_udhaar' => (float) ($udhaar['total_udhaar'] ?? 0),
            'credit_hold_count' => (int) ($udhaar['hold_count'] ?? 0),
            'category_share' => $catShare,
            'near_expiry_batches' => $alerts['near_expiry_batches'],
            'expired_batches' => $alerts['expired_batches'],
            'credit_hold_farmers' => $alerts['credit_hold_farmers'],
            'new_orders_count' => count($alerts['new_orders']),
            'low_stock_count' => count($alerts['low_stock']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function alerts(PDO $pdo, ShopContext $ctx): array
    {
        $expStmt = $pdo->prepare(
            "SELECT b.batch_id, b.product_id, b.batch_no, b.expiry_date, b.qty_on_hand, p.name AS product_name
             FROM batches b
             JOIN products p ON p.product_id = b.product_id AND p.shop_id = b.shop_id
             WHERE b.shop_id = ? AND b.qty_on_hand > 0 AND b.expiry_date <= CURDATE()
             ORDER BY b.expiry_date ASC"
        );
        $expStmt->execute([$ctx->shopId]);
        $expired = $expStmt->fetchAll(PDO::FETCH_ASSOC);

        $near = Inventory::nearExpiryBatches($pdo, $ctx, 45);

        $lowStmt = $pdo->prepare(
            "SELECT p.product_id, p.name, p.sku, p.reorder_level,
                    COALESCE(SUM(CASE WHEN b.expiry_date > CURDATE() THEN b.qty_on_hand ELSE 0 END), 0) AS stock_qty
             FROM products p
             LEFT JOIN batches b ON b.product_id = p.product_id AND b.shop_id = p.shop_id
             WHERE p.shop_id = ?
             GROUP BY p.product_id, p.name, p.sku, p.reorder_level
             HAVING stock_qty <= p.reorder_level
             ORDER BY stock_qty ASC"
        );
        $lowStmt->execute([$ctx->shopId]);
        $lowStock = $lowStmt->fetchAll(PDO::FETCH_ASSOC);

        $holdStmt = $pdo->prepare(
            'SELECT farmer_id, name, mobile, village, udhaar_balance, credit_limit
             FROM farmers
             WHERE shop_id = ? AND credit_hold = 1
             ORDER BY udhaar_balance DESC'
        );
        $holdStmt->execute([$ctx->shopId]);
        $creditHolds = $holdStmt->fetchAll(PDO::FETCH_ASSOC);

        $orderStmt = $pdo->prepare(
            'SELECT order_id, farmer_name, total_amount, step, step_label, created_at
             FROM mini_store_orders
             WHERE shop_id = ? AND step <= 2
             ORDER BY created_at DESC'
        );
        $orderStmt->execute([$ctx->shopId]);
        $newOrders = $orderStmt->fetchAll(PDO::FETCH_ASSOC);

        $conflictStmt = $pdo->prepare(
            "SELECT event_id, payload_json, created_at
             FROM outbox_events
             WHERE shop_id = ? AND event_type = 'billing.conflict' AND status != 'done'
             ORDER BY created_at DESC LIMIT 20"
        );
        $conflictStmt->execute([$ctx->shopId]);
        $conflicts = $conflictStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'expired_batches' => $expired,
            'near_expiry_batches' => $near,
            'low_stock' => $lowStock,
            'credit_hold_farmers' => $creditHolds,
            'new_orders' => $newOrders,
            'billing_conflicts' => $conflicts,
            'total_count' => count($expired) + count($near) + count($lowStock) + count($creditHolds) + count($newOrders) + count($conflicts),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function financialReport(PDO $pdo, ShopContext $ctx, string $from, string $to): array
    {
        $itemStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(ROUND(bi.line_total * (bi.qty - bi.returned_qty) / GREATEST(1, bi.qty), 2)), 0) AS net_sales,
                    COALESCE(SUM(ROUND((bi.line_total - bi.gst_amount) * (bi.qty - bi.returned_qty) / GREATEST(1, bi.qty), 2)), 0) AS taxable_sales,
                    COALESCE(SUM(ROUND(bi.gst_amount * (bi.qty - bi.returned_qty) / GREATEST(1, bi.qty), 2)), 0) AS gst_collected,
                    COALESCE(SUM(ROUND(bi.cost_rate * (bi.qty - bi.returned_qty), 2)), 0) AS cogs
             FROM bill_items bi
             JOIN bills b ON b.bill_id = bi.bill_id AND b.shop_id = bi.shop_id
             WHERE bi.shop_id = ? AND b.status != 'deleted' AND DATE(b.created_at) BETWEEN ? AND ?"
        );
        $itemStmt->execute([$ctx->shopId, $from, $to]);
        $totals = $itemStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $payStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(cash_amount), 0) AS cash_collected,
                    COALESCE(SUM(upi_amount), 0) AS upi_collected,
                    COALESCE(SUM(card_amount), 0) AS card_collected,
                    COALESCE(SUM(udhaar_amount), 0) AS udhaar_issued
             FROM bills
             WHERE shop_id = ? AND status != 'deleted' AND DATE(created_at) BETWEEN ? AND ?"
        );
        $payStmt->execute([$ctx->shopId, $from, $to]);
        $pay = $payStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $expStmt = $pdo->prepare(
            'SELECT expense_id, category, description, amount, expense_date
             FROM expenses
             WHERE shop_id = ? AND expense_date BETWEEN ? AND ?
             ORDER BY expense_date DESC, expense_id DESC'
        );
        $expStmt->execute([$ctx->shopId, $from, $to]);
        $expenses = $expStmt->fetchAll(PDO::FETCH_ASSOC);

        $operatingExpenses = 0.0;
        foreach ($expenses as &$e) {
            $e['amount'] = (float) $e['amount'];
            $operatingExpenses = round($operatingExpenses + $e['amount'], 2);
        }
        unset($e);

        $netSales = round((float) ($totals['net_sales'] ?? 0), 2);
        $taxableSales = round((float) ($totals['taxable_sales'] ?? 0), 2);
        $cogs = round((float) ($totals['cogs'] ?? 0), 2);
        $grossMargin = round($taxableSales - $cogs, 2);
        $operatingProfit = round($grossMargin - $operatingExpenses, 2);

        $udhaarStmt = $pdo->prepare('SELECT COALESCE(SUM(udhaar_balance), 0) FROM farmers WHERE shop_id = ?');
        $udhaarStmt->execute([$ctx->shopId]);
        $outstandingUdhaar = round((float) $udhaarStmt->fetchColumn(), 2);

        $brandStmt = $pdo->prepare(
            "SELECT COALESCE(NULLIF(p.brand, ''), 'Other') AS brand,
                    COALESCE(SUM(ROUND(bi.line_total * (bi.qty - bi.returned_qty) / GREATEST(1, bi.qty), 2)), 0) AS sales_total
             FROM bill_items bi
             JOIN bills b ON b.bill_id = bi.bill_id AND b.shop_id = bi.shop_id
             JOIN products p ON p.product_id = bi.product_id AND p.shop_id = bi.shop_id
             WHERE bi.shop_id = ? AND b.status != 'deleted' AND DATE(b.created_at) BETWEEN ? AND ?
             GROUP BY brand
             ORDER BY sales_total DESC"
        );
        $brandStmt->execute([$ctx->shopId, $from, $to]);
        $brandSales = $brandStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($brandSales as &$bs) {
            $bs['sales_total'] = (float) $bs['sales_total'];
        }
        unset($bs);

        return [
            'from' => $from,
            'to' => $to,
            'net_sales' => $netSales,
            'taxable_sales' => $taxableSales,
            'gst_collected' => round((float) ($totals['gst_collected'] ?? 0), 2),
            'cogs' => $cogs,
            'estimated_gross_margin' => $grossMargin,
            'operating_expenses' => $operatingExpenses,
            'operating_profit' => $operatingProfit,
            'outstanding_udhaar' => $outstandingUdhaar,
            'cash_collected' => round((float) ($pay['cash_collected'] ?? 0), 2),
            'upi_collected' => round((float) ($pay['upi_collected'] ?? 0), 2),
            'card_collected' => round((float) ($pay['card_collected'] ?? 0), 2),
            'udhaar_issued' => round((float) ($pay['udhaar_issued'] ?? 0), 2),
            'brand_sales' => $brandSales,
            'expenses' => $expenses,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function dailyClosingSummary(PDO $pdo, ShopContext $ctx, string $date): array
    {
        $dash = self::dashboard($pdo, $ctx, $date);
        $expStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE shop_id = ? AND expense_date = ?');
        $expStmt->execute([$ctx->shopId, $date]);
        $expensesToday = round((float) $expStmt->fetchColumn(), 2);

        return [
            'date' => $date,
            'bills_count' => $dash['today_bills'],
            'net_sales' => $dash['today_sales'],
            'cash_total' => $dash['cash_total'],
            'upi_total' => $dash['upi_total'],
            'card_total' => $dash['card_total'],
            'udhaar_total' => $dash['udhaar_total'],
            'expenses_total' => $expensesToday,
            'near_expiry_count' => $dash['near_expiry_count'],
            'credit_hold_count' => $dash['credit_hold_count'],
        ];
    }

    public static function exportCsv(PDO $pdo, ShopContext $ctx, string $from, string $to): string
    {
        $stmt = $pdo->prepare(
            "SELECT b.bill_no, b.created_at, COALESCE(f.name, 'Walk-in') AS farmer_name, b.status,
                    b.subtotal, b.gst_total, b.total, b.cash_amount, b.upi_amount, b.card_amount, b.udhaar_amount
             FROM bills b
             LEFT JOIN farmers f ON f.farmer_id = b.farmer_id AND f.shop_id = b.shop_id
             WHERE b.shop_id = ? AND DATE(b.created_at) BETWEEN ? AND ?
             ORDER BY b.created_at ASC, b.bill_id ASC"
        );
        $stmt->execute([$ctx->shopId, $from, $to]);

        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new AppException('csv_export_failed', 'Unable to open temp stream', 500);
        }

        fputcsv($fh, ['bill_no', 'created_at', 'farmer', 'status', 'subtotal', 'gst_total', 'total', 'cash', 'upi', 'card', 'udhaar'], ',', '"', '');
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            fputcsv($fh, [
                $row['bill_no'],
                $row['created_at'],
                $row['farmer_name'],
                $row['status'],
                number_format((float) $row['subtotal'], 2, '.', ''),
                number_format((float) $row['gst_total'], 2, '.', ''),
                number_format((float) $row['total'], 2, '.', ''),
                number_format((float) $row['cash_amount'], 2, '.', ''),
                number_format((float) $row['upi_amount'], 2, '.', ''),
                number_format((float) $row['card_amount'], 2, '.', ''),
                number_format((float) $row['udhaar_amount'], 2, '.', ''),
            ], ',', '"', '');
        }

        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function addExpense(PDO $pdo, ShopContext $ctx, array $req): array
    {
        $category = trim((string) ($req['category'] ?? 'General'));
        $description = trim((string) ($req['description'] ?? ''));
        $amount = round((float) ($req['amount'] ?? 0), 2);
        $date = trim((string) ($req['expense_date'] ?? date('Y-m-d')));

        if ($amount <= 0) {
            throw new AppException('invalid_expense', 'Expense amount must be positive', 422);
        }

        $expenseId = 'exp_' . bin2hex(random_bytes(8));
        $pdo->prepare(
            'INSERT INTO expenses (expense_id, shop_id, category, description, amount, expense_date)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$expenseId, $ctx->shopId, $category, $description, $amount, $date]);

        return [
            'expense_id' => $expenseId,
            'category' => $category,
            'description' => $description,
            'amount' => $amount,
            'expense_date' => $date,
        ];
    }
}
