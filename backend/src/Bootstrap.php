<?php

declare(strict_types=1);

namespace KrushiKendra;

use PDO;

/**
 * Schema migration (idempotent) and demo seed/reset helpers.
 */
final class Bootstrap
{
    public static function migrate(PDO $pdo): void
    {
        $sqlPath = __DIR__ . '/../schema.sql';
        $sql = file_get_contents($sqlPath);
        if ($sql === false) {
            throw new AppException('schema_missing', 'Could not read schema.sql', 500);
        }

        // Strip single-line SQL comments and split statements safely on semicolon + newline.
        $lines = preg_split('/\R/', $sql) ?: [];
        $cleanLines = array_filter($lines, static fn (string $line): bool => !str_starts_with(ltrim($line), '--'));
        $cleanSql = implode("\n", $cleanLines);
        $statements = preg_split('/;\s*(?:\R|$)/', $cleanSql) ?: [];

        foreach ($statements as $statement) {
            $stmt = trim($statement);
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }

        $pdo->exec('ALTER TABLE farmers ADD COLUMN IF NOT EXISTS pin_hash VARCHAR(255) NULL');
        $pdo->exec('ALTER TABLE farmers ADD COLUMN IF NOT EXISTS pin_set_at DATETIME NULL');
    }

    public static function seedDemo(PDO $pdo): void
    {
        $pdo->prepare(
            "INSERT INTO shops (shop_id, name, owner_name, gstin, licences_json, address, phone)
             VALUES (:shop_id, :name, :owner_name, :gstin, :licences, :address, :phone)
             ON DUPLICATE KEY UPDATE name = VALUES(name), owner_name = VALUES(owner_name)"
        )->execute([
            ':shop_id' => 'shop_1',
            ':name' => 'Krushi Kendra Agro Services',
            ':owner_name' => 'Kavya',
            ':gstin' => '27AABCK1234F1Z5',
            ':licences' => json_encode([
                'seed' => 'MH-SEED-2026-0412',
                'fertilizer' => 'MH-FERT-2026-0881',
                'pesticide' => 'MH-PEST-2026-0193',
            ], JSON_THROW_ON_ERROR),
            ':address' => 'Main Market Yard, Taluka Kheda, Dist. Pune 412405',
            ':phone' => '9876500001',
        ]);

        $ownerHash = password_hash('secret', PASSWORD_DEFAULT);
        $pdo->prepare(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role)
             VALUES ('u_owner_1', 'shop_1', 'owner', :hash, 'Kavya', 'owner')"
        )->execute([':hash' => $ownerHash]);

        $products = [
            ['p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 'bag', 0.05, 270.00, 265.00, 20, 'wheat,sugarcane,paddy,urea'],
            ['p_2', 'DAP 50 kg', 'fieldPRO', 'Fertilizers', 'DAP50', '8901000000028', 'bag', 0.05, 1360.00, 1350.00, 15, 'wheat,soybean,cotton,dap'],
            ['p_3', 'Neem Oil 1L', 'Neem Gold', 'Pesticides', 'NEEM1L', '8901000000035', 'bottle', 0.05, 340.00, 320.00, 10, 'cotton,tomato,chili,neem'],
            ['p_4', 'Tomato Hybrid Seed 10g', 'Krushi Seeds', 'Seeds', 'TOM10G', '8901000000042', 'pkt', 0.00, 500.00, 480.00, 12, 'tomato,rabi,vegetables'],
            ['p_5', 'Bio-Grow 250ml', 'Neem Gold', 'Bio-Stimulants', 'BIO250', '8901000000059', 'bottle', 0.12, 210.00, 195.00, 10, 'grapes,onion,bio'],
            ['p_6', 'DSW Adept 500ml', 'AgroChem', 'Pesticides', 'DSW500', '8901000000066', 'bottle', 0.18, 450.00, 420.00, 5, 'cotton,soybean'],
        ];

        $prodStmt = $pdo->prepare(
            "INSERT IGNORE INTO products
             (product_id, shop_id, name, brand, category, sku, barcode, unit, gst_rate, mrp, sale_price, reorder_level, crop_tags, is_published)
             VALUES (?, 'shop_1', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)"
        );
        foreach ($products as $p) {
            $prodStmt->execute($p);
        }

        $today = date('Y-m-d');
        $in12Days = date('Y-m-d', strtotime('+12 days'));
        $in29Days = date('Y-m-d', strtotime('+29 days'));
        $in90Days = date('Y-m-d', strtotime('+90 days'));
        $in180Days = date('Y-m-d', strtotime('+180 days'));
        $expiredDate = date('Y-m-d', strtotime('-13 days', strtotime($today)));

        $batches = [
            ['b_204', 'shop_1', 'p_1', 'B-204', $in90Days, 210, 270.00, 235.00],
            ['b_205', 'shop_1', 'p_2', 'B-205', $in180Days, 64, 1360.00, 1210.00],
            ['b_118', 'shop_1', 'p_3', 'B-118', $in12Days, 8, 340.00, 255.00],
            ['b_301', 'shop_1', 'p_4', 'B-301', $in180Days, 38, 500.00, 390.00],
            ['b_121', 'shop_1', 'p_5', 'B-121', $in29Days, 14, 210.00, 145.00],
            ['b_102', 'shop_1', 'p_6', 'B-102', $expiredDate, 6, 450.00, 340.00],
        ];
        $batchStmt = $pdo->prepare(
            "INSERT IGNORE INTO batches (batch_id, shop_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($batches as $b) {
            $batchStmt->execute($b);
        }

        $farmers = [
            ['f_1', 'shop_1', 'Rameshwar Yadav', '9876543210', 'Kheda', 'hi', 'Wheat, Sugarcane', 4.5, 1, 1000.00, 1000.00, 1],
            ['f_2', 'shop_1', 'Sita Devi', '9811122334', 'Pipalgaon', 'hi', 'Tomato, Onion', 2.0, 1, 5000.00, 2400.00, 0],
            ['f_3', 'shop_1', 'Mahesh Patil', '9822244556', 'Wagholi', 'en', 'Soybean, Cotton', 6.0, 0, 3000.00, 800.00, 0],
        ];
        $farmerStmt = $pdo->prepare(
            "INSERT IGNORE INTO farmers
             (farmer_id, shop_id, name, mobile, village, preferred_language, crops, acreage, consent_whatsapp, credit_limit, udhaar_balance, credit_hold)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($farmers as $f) {
            $farmerStmt->execute($f);
        }

        // Seed demo PIN '1234' for f_1 & f_2 idempotently; f_3 remains NULL for first-login demo.
        $demoPinHash = password_hash('1234', PASSWORD_DEFAULT);
        $pdo->prepare(
            "UPDATE farmers SET pin_hash = ?, pin_set_at = NOW()
             WHERE shop_id = 'shop_1' AND farmer_id IN ('f_1', 'f_2') AND pin_hash IS NULL"
        )->execute([$demoPinHash]);

        $suppliers = [
            ['sup_depot', 'shop_1', 'Company Direct Depot', 1, '1800112233'],
            ['sup_shree', 'shop_1', 'Shree Agro Distributors', 0, '9890011223'],
            ['sup_green', 'shop_1', 'GreenField Traders', 0, '9890044556'],
        ];
        $supStmt = $pdo->prepare(
            "INSERT IGNORE INTO suppliers (supplier_id, shop_id, name, is_company_depot, phone) VALUES (?, ?, ?, ?, ?)"
        );
        foreach ($suppliers as $s) {
            $supStmt->execute($s);
        }

        $quotes = [
            ['q_1', 'shop_1', 'sup_depot', 'p_1', 'Krushi Urea', 235.00, 20, 400.00, 2, 'Depot direct rebate 1% on 50+ bags'],
            ['q_2', 'shop_1', 'sup_shree', 'p_1', 'Neem Gold Urea', 240.00, 10, 250.00, 1, 'Same-day local delivery'],
            ['q_3', 'shop_1', 'sup_green', 'p_1', 'fieldPRO Urea', 232.00, 25, 900.00, 3, 'Bulk freight discount'],
        ];
        $quoteStmt = $pdo->prepare(
            "INSERT IGNORE INTO supplier_quotes (quote_id, shop_id, supplier_id, product_id, brand, unit_price, moq, freight, delivery_days, scheme_note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($quotes as $q) {
            $quoteStmt->execute($q);
        }

        $automations = [
            ['shop_1', 'daily_closing_summary', 1],
            ['shop_1', 'udhaar_reminders', 1],
            ['shop_1', 'expiry_fefo_guard', 1],
            ['shop_1', 'low_stock_draft_po', 0],
            ['shop_1', 'crop_season_campaigns', 0],
        ];
        $autoStmt = $pdo->prepare(
            "INSERT IGNORE INTO automation_settings (shop_id, automation_key, enabled) VALUES (?, ?, ?)"
        );
        foreach ($automations as $a) {
            $autoStmt->execute($a);
        }

        self::seedFarmerSchemes($pdo);
    }

    public static function seedFarmerSchemes(PDO $pdo): void
    {
        $schemes = [
            ['sch_f_1', 'Kisan Combo — 10% off Urea + Pesticide', 'brand', 'Krushi Urea', 'combo_discount_pct', 10.00, 1, 'farmer'],
            ['sch_f_2', 'MRP Cashback ₹20 on 5 kg', 'product', 'p_1', 'cashback_flat', 20.00, 1, 'farmer'],
            ['sch_s_1', 'Bulk Slab — ₹5/bag off on 50+ bags', 'brand', 'Krushi Urea', 'flat_discount', 5.00, 1, 'shop'],
        ];
        $stmt = $pdo->prepare(
            "INSERT IGNORE INTO schemes
             (scheme_id, title, scope_type, scope_id, scheme_type, value, starts_on, ends_on, highlight_eligible, audience)
             VALUES (?, ?, ?, ?, ?, ?, DATE_SUB(CURDATE(), INTERVAL 1 DAY), DATE_ADD(CURDATE(), INTERVAL 30 DAY), ?, ?)"
        );
        foreach ($schemes as $s) {
            $stmt->execute($s);
        }
    }

    public static function resetDemoData(PDO $pdo): void
    {
        $tables = [
            'grn_lines',
            'grns',
            'po_lines',
            'purchase_orders',
            'supplier_quotes',
            'suppliers',
            'udhaar_entries',
            'bill_items',
            'bills',
            'stock_movements',
            'batches',
            'products',
            'farmers',
            'expenses',
            'idempotency_keys',
            'outbox_events',
            'jobs',
            'audit_log',
            'mini_store_orders',
            'automation_settings',
            'login_attempts',
            'schemes',
        ];

        foreach ($tables as $table) {
            $pdo->exec("DELETE FROM {$table}");
        }

        $pdo->exec("UPDATE shops SET last_job_drain_at = NULL");
    }
}
