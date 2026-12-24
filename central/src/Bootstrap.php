<?php

declare(strict_types=1);

namespace KrushiKendra\Central;

use KrushiKendra\Central\Domain\Ingest;
use PDO;

/**
 * Idempotent Central schema migration.
 */
final class Bootstrap
{
    public static function migrate(PDO $pdo): void
    {
        $sqlPath = __DIR__ . '/../schema.sql';
        $sql = file_get_contents($sqlPath);
        if ($sql === false) {
            throw new AppException('schema_missing', 'Could not read central/schema.sql', 500);
        }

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

        $pdo->exec("ALTER TABLE schemes ADD COLUMN IF NOT EXISTS audience ENUM('shop','farmer') NOT NULL DEFAULT 'shop'");
    }

    public static function seedCore(PDO $pdo): void
    {
        $hash = Auth::hashPassword('secret');
        $pdo->prepare(
            "INSERT IGNORE INTO admin_users (admin_id, username, password_hash, full_name, role)
             VALUES ('admin_1', 'admin', ?, 'Company Operations Lead', 'admin')"
        )->execute([$hash]);

        $pdo->prepare(
            "INSERT IGNORE INTO shops (shop_id, name, gstin, owner_phone, status)
             VALUES ('shop_1', 'Krushi Kendra Agro Services', '27AABCK1234F1Z5', '9876500001', 'pending')"
        )->execute();

        self::seedCatalog($pdo);
    }

    public static function seedCatalog(PDO $pdo): void
    {
        $brands = [
            ['brand_krushi', 'Krushi Gold', 1],
            ['brand_harit', 'Harit Crop', 1],
            ['brand_comp', 'Bayer CropScience', 0],
        ];
        $brandStmt = $pdo->prepare(
            'INSERT IGNORE INTO brands (brand_id, name, is_company_brand) VALUES (?, ?, ?)'
        );
        foreach ($brands as $b) {
            $brandStmt->execute($b);
        }

        $products = [
            ['cp_1', 'Krushi Gold Urea 45 kg', 'brand_krushi', 'Fertilizers', 0.0500, 290.00, 270.00, 1],
            ['cp_2', 'Krushi Gold DAP 50 kg', 'brand_krushi', 'Fertilizers', 0.0500, 1380.00, 1350.00, 1],
            ['cp_3', 'Harit Hybrid Cotton BG-II', 'brand_harit', 'Seeds', 0.0000, 864.00, 825.00, 1],
            ['cp_4', 'Harit NPK 19-19-19 Water Soluble', 'brand_harit', 'Fertilizers', 0.1200, 180.00, 165.00, 1],
            ['cp_5', 'Bayer Confidor 100 ml', 'brand_comp', 'Pesticides', 0.1800, 420.00, 395.00, 0],
            ['cp_6', 'Bayer Roundup Herbicide 1 L', 'brand_comp', 'Pesticides', 0.1800, 560.00, 520.00, 0],
        ];
        $prodStmt = $pdo->prepare(
            'INSERT IGNORE INTO company_products
             (product_id, name, brand_id, category, gst_rate, mrp, sale_price, is_company_brand)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($products as $p) {
            $prodStmt->execute($p);
        }

        $schemes = [
            ['sch_1', 'Rabi Bulk Urea Rebate 5%', 'brand', 'brand_krushi', 'margin_rebate_pct', 5.00, '2026-01-01', '2027-12-31', 1, 'shop'],
            ['sch_2', 'Water-Soluble Foliar Boost Rs 15/pack', 'product', 'cp_4', 'flat_discount', 15.00, '2026-01-01', '2027-12-31', 1, 'shop'],
            ['sch_3', 'Kisan Combo — 10% off Urea + Pesticide', 'brand', 'brand_krushi', 'combo_discount_pct', 10.00, '2026-01-01', '2027-12-31', 1, 'farmer'],
            ['sch_4', 'MRP Cashback ₹20 on 5 kg', 'product', 'cp_4', 'cashback_flat', 20.00, '2026-01-01', '2027-12-31', 1, 'farmer'],
        ];
        $schStmt = $pdo->prepare(
            'INSERT IGNORE INTO schemes
             (scheme_id, title, scope_type, scope_id, scheme_type, value, starts_on, ends_on, highlight_eligible, audience)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($schemes as $s) {
            $schStmt->execute($s);
        }

        $distributors = [
            ['dist_1', 'Krushi Central Nashik Depot', 'company_depot', 'Western India', '["brand_krushi","brand_harit"]'],
            ['dist_2', 'Ganga Agro Distributors Kanpur', 'authorized_distributor', 'Northern India', '["brand_krushi","brand_comp"]'],
            ['dist_3', 'Malwa Farm Supply Indore', 'authorized_distributor', 'Central India', '["brand_harit","brand_comp"]'],
        ];
        $distStmt = $pdo->prepare(
            'INSERT IGNORE INTO distributors (distributor_id, name, type, region, brands_json) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($distributors as $d) {
            $distStmt->execute($d);
        }
    }

    public static function seedDemo(PDO $pdo): void
    {
        self::seedCore($pdo);

        $existing = (int) $pdo->query("SELECT COUNT(*) FROM sync_events WHERE shop_id = 'shop_f1'")->fetchColumn();
        if ($existing > 0) {
            return;
        }

        $fakeShops = [
            ['shop_f1', 'Demo Agro Traders — Kanpur', '09AABCD1111F1Z1', '9876500101', 'demo-token-1'],
            ['shop_f2', 'Demo Farm Supply — Nashik', '27AABCD2222F1Z2', '9876500102', 'demo-token-2'],
            ['shop_f3', 'Demo Kisan Mart — Indore', '23AABCD3333F1Z3', '9876500103', 'demo-token-3'],
        ];
        $shopStmt = $pdo->prepare(
            "INSERT IGNORE INTO shops (shop_id, name, gstin, owner_phone, central_token_hash, status)
             VALUES (?, ?, ?, ?, ?, 'active')"
        );
        foreach ($fakeShops as $s) {
            $shopStmt->execute([$s[0], $s[1], $s[2], $s[3], Auth::hashToken($s[4])]);
        }

        mt_srand(20261223);
        $catalogItems = [
            ['product_name' => 'Krushi Gold Urea 45 kg', 'category' => 'Fertilizers', 'brand' => 'Krushi Gold', 'unit' => 270.0, 'gst_rate' => 0.05],
            ['product_name' => 'Krushi Gold DAP 50 kg', 'category' => 'Fertilizers', 'brand' => 'Krushi Gold', 'unit' => 1350.0, 'gst_rate' => 0.05],
            ['product_name' => 'Harit Hybrid Cotton BG-II', 'category' => 'Seeds', 'brand' => 'Harit Crop', 'unit' => 825.0, 'gst_rate' => 0.00],
            ['product_name' => 'Harit NPK 19-19-19 Water Soluble', 'category' => 'Fertilizers', 'brand' => 'Harit Crop', 'unit' => 165.0, 'gst_rate' => 0.12],
            ['product_name' => 'Bayer Confidor 100 ml', 'category' => 'Pesticides', 'brand' => 'Bayer CropScience', 'unit' => 395.0, 'gst_rate' => 0.18],
            ['product_name' => 'Bayer Roundup Herbicide 1 L', 'category' => 'Pesticides', 'brand' => 'Bayer CropScience', 'unit' => 520.0, 'gst_rate' => 0.18],
        ];

        $baseDate = new \DateTimeImmutable('today');

        foreach ($fakeShops as $shopIdx => $shop) {
            $shopId = $shop[0];
            $events = [];
            $eventId = 1;

            for ($daysAgo = 29; $daysAgo >= 0; $daysAgo--) {
                $dayStr = $baseDate->modify("-{$daysAgo} days")->format('Y-m-d');
                for ($b = 0; $b < 2; $b++) {
                    $item = $catalogItems[mt_rand(0, count($catalogItems) - 1)];
                    $qty = mt_rand(1, 5);
                    $sub = round($item['unit'] * $qty, 2);
                    $gst = round($sub * $item['gst_rate'], 2);
                    $total = round($sub + $gst, 2);

                    $splitRoll = mt_rand(1, 10);
                    $cash = $splitRoll <= 5 ? $total : round($total * 0.4, 2);
                    $upi = ($splitRoll > 5 && $splitRoll <= 8) ? round($total - $cash, 2) : 0.0;
                    $udhaar = round($total - $cash - $upi, 2);

                    $creditLimit = 10000.0;
                    $udhaarBal = ($shopIdx === 1 && $daysAgo === 2 && $b === 1) ? 11400.0 : round(1200.0 + ($udhaar * 2), 2);
                    if ($shopIdx === 1 && $daysAgo === 2 && $b === 1) {
                        $udhaar = round($total, 2);
                        $cash = 0.0;
                        $upi = 0.0;
                    }

                    $billedAt = sprintf('%sT%02d:15:00+05:30', $dayStr, 10 + ($b * 4));
                    $events[] = [
                        'event_id' => $eventId,
                        'event_type' => 'bill.created',
                        'created_at' => $billedAt,
                        'payload_json' => (string) json_encode([
                            'bill_id' => sprintf('%s_b_%d', $shopId, $eventId),
                            'bill_no' => sprintf('DEMO-%d-%03d', $shopIdx + 1, $eventId),
                            'client_bill_id' => sprintf('demo-%s-%d', $shopId, $eventId),
                            'farmer_id' => sprintf('f_%s_%d', $shopId, ($eventId % 4) + 1),
                            'billed_at' => $billedAt,
                            'total' => $total,
                            'gst_total' => $gst,
                            'payment' => [
                                'cash' => $cash,
                                'upi' => $upi,
                                'card' => 0.0,
                                'udhaar' => $udhaar,
                            ],
                            'credit_snapshot' => [
                                'credit_limit' => $creditLimit,
                                'udhaar_balance' => $udhaarBal,
                            ],
                            'lines' => [[
                                'product_name' => $item['product_name'],
                                'category' => $item['category'],
                                'brand' => $item['brand'],
                                'qty' => $qty,
                                'amount' => $total,
                            ]],
                        ]),
                    ];
                    $eventId++;
                }

                if ($daysAgo % 3 === 0) {
                    $repayAmt = (float) mt_rand(400, 900);
                    $paidAt = sprintf('%sT18:30:00+05:30', $dayStr);
                    $events[] = [
                        'event_id' => $eventId,
                        'event_type' => 'udhaar.repayment',
                        'created_at' => $paidAt,
                        'payload_json' => (string) json_encode([
                            'farmer_id' => sprintf('f_%s_1', $shopId),
                            'amount' => $repayAmt,
                            'mode' => 'cash',
                            'paid_at' => $paidAt,
                        ]),
                    ];
                    $eventId++;
                }
            }

            foreach (array_chunk($events, 100) as $batch) {
                Ingest::handshake($pdo, $shopId, 0, $batch);
            }
        }
    }

    public static function demoReset(PDO $pdo): void
    {
        $pdo->exec('DELETE FROM sync_events');
        $pdo->exec('DELETE FROM shop_daily_sales');
        $pdo->exec('DELETE FROM shops');
        $pdo->exec('DELETE FROM admin_users');
        $pdo->exec('DELETE FROM schemes');
        $pdo->exec('DELETE FROM company_products');
        $pdo->exec('DELETE FROM brands');
        $pdo->exec('DELETE FROM distributors');
        self::seedDemo($pdo);
    }
}
