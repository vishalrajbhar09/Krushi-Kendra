<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\AppException;
use KrushiKendra\Jobs;
use KrushiKendra\ShopContext;
use PDO;

/**
 * 5 request-triggered lazy automations generating draft payloads (never auto-send, never auto-order).
 */
final class Automations
{
    /**
     * @return array<string, mixed>
     */
    public static function buildClosingSummary(PDO $pdo, ShopContext $ctx, string $date): array
    {
        $summary = Reports::dailyClosingSummary($pdo, $ctx, $date);
        $text = sprintf(
            "Daily Closing (%s): %d bills | Net Sales Rs %.2f | Cash Rs %.2f | UPI Rs %.2f | Udhaar Rs %.2f | Expenses Rs %.2f",
            $date,
            $summary['bills_count'],
            $summary['net_sales'],
            $summary['cash_total'],
            $summary['upi_total'],
            $summary['udhaar_total'],
            $summary['expenses_total']
        );

        return $summary + [
            'text' => $text,
            'wa_url' => 'https://wa.me/?text=' . rawurlencode($text),
            'generated_on_request' => true,
        ];
    }

    /**
     * Consent-gated Udhaar reminder drafts (consent_whatsapp = 1 only).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function buildUdhaarReminders(PDO $pdo, ShopContext $ctx): array
    {
        $stmt = $pdo->prepare(
            'SELECT farmer_id, name, mobile, preferred_language, udhaar_balance
             FROM farmers
             WHERE shop_id = ? AND consent_whatsapp = 1 AND udhaar_balance > 0
             ORDER BY udhaar_balance DESC'
        );
        $stmt->execute([$ctx->shopId]);
        $farmers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $shopStmt = $pdo->prepare('SELECT name FROM shops WHERE shop_id = ? LIMIT 1');
        $shopStmt->execute([$ctx->shopId]);
        $shopName = (string) ($shopStmt->fetchColumn() ?: 'Krushi Kendra');

        $drafts = [];
        foreach ($farmers as $f) {
            $bal = (float) $f['udhaar_balance'];
            $text = $f['preferred_language'] === 'hi'
                ? sprintf('नमस्ते %s जी, %s पर आपका बकाया उधार ₹%.2f है।', $f['name'], $shopName, $bal)
                : sprintf('Namaste %s, your Udhaar balance at %s is Rs %.2f.', $f['name'], $shopName, $bal);

            $digits = preg_replace('/\D+/', '', (string) $f['mobile']) ?? '';
            if (strlen($digits) === 10) {
                $digits = '91' . $digits;
            }

            $drafts[] = [
                'farmer_id' => (string) $f['farmer_id'],
                'farmer_name' => (string) $f['name'],
                'mobile' => (string) $f['mobile'],
                'udhaar_balance' => $bal,
                'text' => $text,
                'wa_url' => 'https://wa.me/' . $digits . '?text=' . rawurlencode($text),
            ];
        }

        return $drafts;
    }

    /**
     * @return array<string, mixed>
     */
    public static function expiryGuardStatus(PDO $pdo, ShopContext $ctx): array
    {
        $alerts = Reports::alerts($pdo, $ctx);
        return [
            'always_on' => true,
            'expired_count' => count($alerts['expired_batches']),
            'near_expiry_count' => count($alerts['near_expiry_batches']),
        ];
    }

    /**
     * Creates draft-only POs for low-stock products (status='draft', never submitted).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function buildDraftPos(PDO $pdo, ShopContext $ctx): array
    {
        $suggestions = Procurement::suggestPurchases($pdo, $ctx);
        $created = [];

        foreach ($suggestions as $sug) {
            $best = $sug['best_supplier'] ?? null;
            if (!is_array($best)) {
                continue;
            }

            // Skip if a draft PO already exists for this product
            $dupStmt = $pdo->prepare(
                "SELECT po.po_id
                 FROM purchase_orders po
                 JOIN po_lines pl ON pl.po_id = po.po_id AND pl.shop_id = po.shop_id
                 WHERE po.shop_id = ? AND po.status = 'draft' AND pl.product_id = ?
                 LIMIT 1"
            );
            $dupStmt->execute([$ctx->shopId, $sug['product_id']]);
            if ($dupStmt->fetchColumn() !== false) {
                continue;
            }

            $po = Procurement::createPo($pdo, $ctx, [
                'supplier_id' => $best['supplier_id'],
                'status' => 'draft',
                'notes' => 'Auto-drafted for low stock (owner must review & submit)',
                'lines' => [[
                    'product_id' => $sug['product_id'],
                    'ordered_qty' => $sug['suggested_qty'],
                    'unit_price' => $best['unit_price'],
                ]],
            ]);
            $created[] = $po;
        }

        return $created;
    }

    /**
     * Opt-in crop-season campaign drafts (consent_whatsapp = 1 only).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function buildCropCampaigns(PDO $pdo, ShopContext $ctx, ?string $cropFilter = null): array
    {
        $params = [$ctx->shopId];
        $where = ['shop_id = ?', 'consent_whatsapp = 1'];
        if ($cropFilter !== null && trim($cropFilter) !== '') {
            $where[] = 'crops LIKE ?';
            $params[] = '%' . trim($cropFilter) . '%';
        }

        $stmt = $pdo->prepare(
            'SELECT farmer_id, name, mobile, preferred_language, crops
             FROM farmers
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY farmer_id ASC'
        );
        $stmt->execute($params);
        $farmers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $campaigns = [];
        foreach ($farmers as $f) {
            $cropLabel = $cropFilter ?: ((string) $f['crops'] ?: 'seasonal crops');
            $text = sprintf(
                'Krushi Kendra Advisory for %s (%s): Fresh seeds & fertilizers available. Visit store or reply on Mini-Store.',
                $f['name'],
                $cropLabel
            );
            $digits = preg_replace('/\D+/', '', (string) $f['mobile']) ?? '';
            if (strlen($digits) === 10) {
                $digits = '91' . $digits;
            }
            $campaigns[] = [
                'farmer_id' => (string) $f['farmer_id'],
                'farmer_name' => (string) $f['name'],
                'crops' => (string) $f['crops'],
                'text' => $text,
                'wa_url' => 'https://wa.me/' . $digits . '?text=' . rawurlencode($text),
            ];
        }

        return $campaigns;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listSettings(PDO $pdo, ShopContext $ctx): array
    {
        $defaults = [
            'daily_closing_summary' => true,
            'udhaar_reminders' => true,
            'expiry_fefo_guard' => true,
            'low_stock_draft_po' => false,
            'crop_season_campaigns' => false,
        ];

        $stmt = $pdo->prepare('SELECT automation_key, enabled FROM automation_settings WHERE shop_id = ?');
        $stmt->execute([$ctx->shopId]);
        $saved = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $saved[(string) $row['automation_key']] = ((int) $row['enabled']) === 1;
        }

        $out = [];
        foreach ($defaults as $key => $def) {
            $enabled = $key === 'expiry_fefo_guard' ? true : ($saved[$key] ?? $def);
            $out[] = [
                'key' => $key,
                'enabled' => $enabled,
                'locked' => $key === 'expiry_fefo_guard',
                'mode' => 'LAZY / ON REQUEST',
            ];
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function toggleSetting(PDO $pdo, ShopContext $ctx, string $key, bool $enabled): array
    {
        if ($key === 'expiry_fefo_guard' && !$enabled) {
            throw new AppException('guard_locked', 'Expiry / FEFO Guard cannot be disabled', 422);
        }

        $allowed = ['daily_closing_summary', 'udhaar_reminders', 'expiry_fefo_guard', 'low_stock_draft_po', 'crop_season_campaigns'];
        if (!in_array($key, $allowed, true)) {
            throw new AppException('invalid_automation_key', "Unknown automation key {$key}", 404);
        }

        $pdo->prepare(
            'INSERT INTO automation_settings (shop_id, automation_key, enabled)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)'
        )->execute([$ctx->shopId, $key, $enabled ? 1 : 0]);

        return ['key' => $key, 'enabled' => $enabled];
    }

    /**
     * Request-triggered run across enabled automations; drains due jobs and queues draft events.
     *
     * @return array<string, mixed>
     */
    public static function runOnRequest(PDO $pdo, ShopContext $ctx, ?string $date = null): array
    {
        $runDate = $date ?? date('Y-m-d');
        $settings = [];
        foreach (self::listSettings($pdo, $ctx) as $s) {
            $settings[$s['key']] = (bool) $s['enabled'];
        }

        $closing = ($settings['daily_closing_summary'] ?? true) ? self::buildClosingSummary($pdo, $ctx, $runDate) : null;
        $reminders = ($settings['udhaar_reminders'] ?? true) ? self::buildUdhaarReminders($pdo, $ctx) : [];
        $expiry = self::expiryGuardStatus($pdo, $ctx);
        $draftPos = ($settings['low_stock_draft_po'] ?? false) ? self::buildDraftPos($pdo, $ctx) : [];
        $campaigns = ($settings['crop_season_campaigns'] ?? false) ? self::buildCropCampaigns($pdo, $ctx) : [];

        if ($closing !== null) {
            Jobs::enqueue($pdo, $ctx, 'daily.closing_summary', "closing:{$ctx->shopId}:{$runDate}", date('Y-m-d H:i:s'), $closing);
        }
        foreach ($reminders as $rem) {
            Jobs::enqueue(
                $pdo,
                $ctx,
                'udhaar.reminder',
                "rem:{$ctx->shopId}:{$rem['farmer_id']}:{$runDate}",
                date('Y-m-d H:i:s'),
                $rem
            );
        }

        $drained = Jobs::drain($pdo, $ctx, null, force: true);

        return [
            'date' => $runDate,
            'drained_jobs' => $drained,
            'closing_summary' => $closing,
            'udhaar_reminders' => $reminders,
            'expiry_guard' => $expiry,
            'draft_pos' => $draftPos,
            'crop_campaigns' => $campaigns,
        ];
    }
}
