<?php

declare(strict_types=1);

namespace KrushiKendra;

use PDO;

/**
 * Builds structured A4 GST tax invoice and 80 mm thermal slip payloads from committed bill rows.
 */
final class PrintForms
{
    /**
     * @return array<string, mixed>
     */
    public static function buildPayload(PDO $pdo, ShopContext $ctx, string $billId): array
    {
        $stmt = $pdo->prepare(
            'SELECT b.bill_id, b.bill_no, b.counter_id, b.farmer_id, b.status,
                    b.subtotal, b.gst_total, b.total, b.cash_amount, b.upi_amount, b.upi_ref,
                    b.card_amount, b.udhaar_amount, b.created_at,
                    s.name AS shop_name, s.owner_name, s.gstin, s.licences_json, s.address AS shop_address, s.phone AS shop_phone,
                    f.name AS farmer_name, f.mobile AS farmer_mobile, f.village AS farmer_village
             FROM bills b
             JOIN shops s ON s.shop_id = b.shop_id
             LEFT JOIN farmers f ON f.farmer_id = b.farmer_id AND f.shop_id = b.shop_id
             WHERE b.shop_id = ? AND b.bill_id = ?
             LIMIT 1'
        );
        $stmt->execute([$ctx->shopId, $billId]);
        $bill = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($bill)) {
            throw new AppException('bill_not_found', "Bill {$billId} not found", 404);
        }

        $itemStmt = $pdo->prepare(
            'SELECT bi.item_id, bi.product_id, bi.batch_id, bi.qty, bi.returned_qty,
                    bi.rate, bi.gst_rate, bi.gst_amount, bi.line_total,
                    p.name AS product_name, p.sku, p.unit,
                    bt.batch_no, bt.expiry_date
             FROM bill_items bi
             JOIN products p ON p.product_id = bi.product_id AND p.shop_id = bi.shop_id
             JOIN batches bt ON bt.batch_id = bi.batch_id AND bt.shop_id = bi.shop_id
             WHERE bi.shop_id = ? AND bi.bill_id = ?
             ORDER BY bi.item_id ASC'
        );
        $itemStmt->execute([$ctx->shopId, $billId]);
        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $formattedItems = [];
        $thermalLines = [];
        foreach ($items as $item) {
            $qty = (int) $item['qty'];
            $rate = (float) $item['rate'];
            $gstRate = (float) $item['gst_rate'];
            $gstAmt = (float) $item['gst_amount'];
            $lineTotal = (float) $item['line_total'];
            $formattedItems[] = [
                'item_id' => (string) $item['item_id'],
                'product_id' => (string) $item['product_id'],
                'product_name' => (string) $item['product_name'],
                'sku' => (string) $item['sku'],
                'unit' => (string) $item['unit'],
                'batch_id' => (string) $item['batch_id'],
                'batch_no' => (string) $item['batch_no'],
                'expiry_date' => (string) $item['expiry_date'],
                'qty' => $qty,
                'returned_qty' => (int) $item['returned_qty'],
                'rate' => $rate,
                'gst_rate' => $gstRate,
                'gst_amount' => $gstAmt,
                'line_total' => $lineTotal,
            ];
            $thermalLines[] = sprintf(
                '%s x%d @%.2f = %.2f',
                (string) $item['product_name'],
                $qty,
                $rate,
                $lineTotal
            );
        }

        $licences = json_decode((string) ($bill['licences_json'] ?? '{}'), true) ?: [];

        return [
            'a4' => [
                'bill_id' => (string) $bill['bill_id'],
                'bill_no' => (string) $bill['bill_no'],
                'status' => (string) $bill['status'],
                'created_at' => (string) $bill['created_at'],
                'shop' => [
                    'name' => (string) $bill['shop_name'],
                    'owner_name' => (string) $bill['owner_name'],
                    'gstin' => (string) $bill['gstin'],
                    'licences' => $licences,
                    'address' => (string) ($bill['shop_address'] ?? ''),
                    'phone' => (string) $bill['shop_phone'],
                ],
                'farmer' => $bill['farmer_id'] !== null ? [
                    'farmer_id' => (string) $bill['farmer_id'],
                    'name' => (string) ($bill['farmer_name'] ?? ''),
                    'mobile' => (string) ($bill['farmer_mobile'] ?? ''),
                    'village' => (string) ($bill['farmer_village'] ?? ''),
                ] : null,
                'items' => $formattedItems,
                'subtotal' => (float) $bill['subtotal'],
                'gst_total' => (float) $bill['gst_total'],
                'total' => (float) $bill['total'],
                'payment' => [
                    'cash' => (float) $bill['cash_amount'],
                    'upi' => (float) $bill['upi_amount'],
                    'upi_ref' => $bill['upi_ref'],
                    'card' => (float) $bill['card_amount'],
                    'udhaar' => (float) $bill['udhaar_amount'],
                ],
            ],
            'thermal_80mm' => [
                'shop_name' => (string) $bill['shop_name'],
                'gstin' => (string) $bill['gstin'],
                'bill_no' => (string) $bill['bill_no'],
                'date' => (string) $bill['created_at'],
                'lines' => $thermalLines,
                'subtotal' => (float) $bill['subtotal'],
                'gst_total' => (float) $bill['gst_total'],
                'total' => (float) $bill['total'],
            ],
        ];
    }

    public static function renderA4Invoice(PDO $pdo, ShopContext $ctx, string $billId): string
    {
        $payload = self::buildPayload($pdo, $ctx, $billId);
        $a4 = $payload['a4'];
        $shop = $a4['shop'];
        $esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $licenceParts = [];
        foreach ($shop['licences'] as $k => $v) {
            $licenceParts[] = strtoupper((string) $k) . ': ' . (string) $v;
        }
        $licenceLine = implode(' | ', $licenceParts);

        $rowsHtml = '';
        foreach ($a4['items'] as $idx => $item) {
            $rowsHtml .= sprintf(
                '<tr><td>%d</td><td>%s<div class="mono">%s · Exp %s</div></td><td class="num">%d</td><td class="num">₹%.2f</td><td class="num">%.0f%%</td><td class="num">₹%.2f</td><td class="num">₹%.2f</td></tr>',
                $idx + 1,
                $esc($item['product_name']),
                $esc($item['batch_no']),
                $esc($item['expiry_date']),
                (int) $item['qty'],
                (float) $item['rate'],
                ((float) $item['gst_rate']) * 100,
                (float) $item['gst_amount'],
                (float) $item['line_total']
            );
        }

        $farmerHtml = $a4['farmer'] !== null
            ? sprintf(
                '<div><strong>Party:</strong> %s (%s) · %s</div>',
                $esc($a4['farmer']['name']),
                $esc($a4['farmer']['mobile']),
                $esc($a4['farmer']['village'])
            )
            : '<div><strong>Party:</strong> Walk-in Counter Sale</div>';

        return sprintf(
            '<!doctype html><html><head><meta charset="utf-8"><title>Tax Invoice %s</title>'
            . '<style>body{font-family:Georgia,serif;background:#fbf8f0;color:#3e4420;margin:0;padding:28px}'
            . '.inv{max-width:780px;margin:0 auto;border:1px solid #ded5c3;padding:24px;background:#fbf8f0}'
            . '.mono{font-family:ui-monospace,monospace;font-size:11px;color:#62605b}'
            . 'table{width:100%%;border-collapse:collapse;margin-top:16px}'
            . 'th,td{padding:8px 10px;border-bottom:1px solid #ded5c3;text-align:left;font-size:13px}'
            . '.num{text-align:right;font-variant-numeric:tabular-nums}'
            . '</style></head><body><div class="inv">'
            . '<div class="mono">GST TAX INVOICE · A4</div>'
            . '<h1 style="margin:6px 0">%s</h1>'
            . '<div class="mono">GSTIN: %s %s</div>'
            . '<div style="margin-top:8px;font-size:12px">%s · %s</div>'
            . '<hr style="border:0;border-top:1px solid #ded5c3;margin:14px 0"/>'
            . '<div style="display:flex;justify-content:space-between;font-size:13px">%s<div class="mono">BILL NO: %s<br/>DATE: %s</div></div>'
            . '<table><thead><tr><th>#</th><th>Item / Batch</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">GST</th><th class="num">Tax</th><th class="num">Amount</th></tr></thead><tbody>%s</tbody></table>'
            . '<div style="margin-top:16px;text-align:right"><div>Subtotal: ₹%.2f</div><div>GST Total: ₹%.2f</div><h2 style="margin:6px 0">Total: ₹%.2f</h2></div>'
            . '<div class="mono" style="margin-top:24px">Authorised Signatory · %s</div>'
            . '</div></body></html>',
            $esc($a4['bill_no']),
            $esc($shop['name']),
            $esc($shop['gstin']),
            $licenceLine !== '' ? '· ' . $esc($licenceLine) : '',
            $esc($shop['address']),
            $esc($shop['phone']),
            $farmerHtml,
            $esc($a4['bill_no']),
            $esc($a4['created_at']),
            $rowsHtml,
            (float) $a4['subtotal'],
            (float) $a4['gst_total'],
            (float) $a4['total'],
            $esc($shop['owner_name'])
        );
    }

    public static function render80mmSlip(PDO $pdo, ShopContext $ctx, string $billId): string
    {
        $payload = self::buildPayload($pdo, $ctx, $billId);
        $slip = $payload['thermal_80mm'];
        $esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $linesHtml = '';
        foreach ($slip['lines'] as $line) {
            $linesHtml .= '<div>' . $esc($line) . '</div>';
        }

        return sprintf(
            '<!doctype html><html><head><meta charset="utf-8"><title>Receipt %s</title>'
            . '<style>body{font-family:ui-monospace,monospace;width:80mm;margin:0;padding:8px;font-size:12px;color:#000}'
            . '.c{text-align:center}.hr{border-top:1px dashed #000;margin:6px 0}</style></head>'
            . '<body><div class="c"><strong>%s</strong><div>GSTIN: %s</div><div>80mm THERMAL SLIP</div></div>'
            . '<div class="hr"></div><div>Bill: %s</div><div>Date: %s</div><div class="hr"></div>'
            . '%s<div class="hr"></div><div>Subtotal: Rs %.2f</div><div>GST: Rs %.2f</div>'
            . '<div><strong>TOTAL: Rs %.2f</strong></div></body></html>',
            $esc($slip['bill_no']),
            $esc($slip['shop_name']),
            $esc($slip['gstin']),
            $esc($slip['bill_no']),
            $esc($slip['date']),
            $linesHtml,
            (float) $slip['subtotal'],
            (float) $slip['gst_total'],
            (float) $slip['total']
        );
    }
}
