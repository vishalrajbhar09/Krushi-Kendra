<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Automations;
use KrushiKendra\Domain\Billing;
use KrushiKendra\Domain\Crm;
use KrushiKendra\Domain\Reports;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class ReportsAutomationsTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private ShopContext $ctx;

    protected function setUp(): void
    {
        $this->config = Config::fromEnv($_ENV + $_SERVER + [
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => getenv('DB_NAME') ?: 'krushi_kendra',
            'DB_USER' => getenv('DB_USER') ?: 'kk_user',
            'DB_PASS' => getenv('DB_PASS') ?: 'kk_pass',
            'APP_SECRET' => getenv('APP_SECRET') ?: 'dev-secret-krushi-kendra-2026',
            'DEMO_MODE' => 'true',
        ]);
        $this->pdo = (new Database($this->config))->pdo();
        Bootstrap::migrate($this->pdo);
        Bootstrap::resetDemoData($this->pdo);

        $this->pdo->exec(
            "INSERT INTO shops (shop_id, name, owner_name, gstin)
             VALUES ('shop_1', 'Krushi Kendra', 'Kavya', '27AABCK1234F1Z5')
             ON DUPLICATE KEY UPDATE name = VALUES(name)"
        );
        $this->pdo->exec(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role)
             VALUES ('u_owner_1', 'shop_1', 'owner', '" . Auth::hashPassword('secret') . "', 'Kavya', 'owner')"
        );
        $this->pdo->exec(
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price, reorder_level, crop_tags)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.00, 500.00, 500.00, 20, 'wheat,sugarcane')"
        );
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+20 days')) . "', 15, 500.00, 400.00)"
        );
        $this->pdo->exec(
            "INSERT INTO suppliers (shop_id, supplier_id, name, is_company_depot, phone)
             VALUES ('shop_1', 'sup_1', 'Company Direct Depot', 1, '1800112233')"
        );
        $this->pdo->exec(
            "INSERT INTO supplier_quotes (quote_id, shop_id, supplier_id, product_id, brand, unit_price, moq, freight, delivery_days)
             VALUES ('q_1', 'shop_1', 'sup_1', 'p_1', 'Krushi Urea', 400.00, 10, 100.00, 2)"
        );

        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    public function testFinancialReportMath(): void
    {
        $f = Crm::createFarmer($this->pdo, $this->ctx, [
            'name' => 'Rameshwar',
            'mobile' => '9876543210',
            'credit_limit' => 5000,
            'consent_whatsapp' => 1,
        ]);

        // 10 units * 500 (0% GST) = 5000 net sales, cost = 10 * 400 = 4000 -> gross margin = 1000
        // 3800 cash + 1200 udhaar
        Billing::create($this->pdo, $this->ctx, [
            'client_bill_id' => 'rep-1',
            'farmer_id' => $f['farmer_id'],
            'payment' => [
                'mode' => 'split',
                'splits' => [
                    ['mode' => 'cash', 'amount' => 3800],
                    ['mode' => 'udhaar', 'amount' => 1200],
                ],
            ],
            'items' => [['product_id' => 'p_1', 'batch_id' => 'b_1', 'qty' => 10, 'rate' => 500, 'gst_rate' => 0.0]],
        ], 'rep-k1');

        Reports::addExpense($this->pdo, $this->ctx, [
            'category' => 'Rent & Utilities',
            'description' => 'Shop rent',
            'amount' => 800,
            'expense_date' => date('Y-m-d'),
        ]);

        $from = date('Y-m-01');
        $to = date('Y-m-t');
        $r = Reports::financialReport($this->pdo, $this->ctx, $from, $to);

        $this->assertEquals(5000.0, $r['net_sales']);
        $this->assertEquals(800.0, $r['operating_expenses']);
        $this->assertEquals(1000.0, $r['estimated_gross_margin']);
        $this->assertEquals($r['estimated_gross_margin'] - 800.0, $r['operating_profit']);
        $this->assertEquals(1200.0, $r['outstanding_udhaar']);

        $csv = Reports::exportCsv($this->pdo, $this->ctx, $from, $to);
        $this->assertStringContainsString('5000.00', $csv);
    }

    public function testRemindersAndCampaignsRespectConsent(): void
    {
        $yes = Crm::createFarmer($this->pdo, $this->ctx, [
            'name' => 'Sita Devi',
            'mobile' => '9811122334',
            'crops' => 'Wheat, Tomato',
            'credit_limit' => 5000,
            'udhaar_balance' => 900,
            'consent_whatsapp' => 1,
        ]);
        $no = Crm::createFarmer($this->pdo, $this->ctx, [
            'name' => 'Mahesh',
            'mobile' => '9822244556',
            'crops' => 'Wheat',
            'credit_limit' => 5000,
            'udhaar_balance' => 700,
            'consent_whatsapp' => 0,
        ]);

        $reminders = Automations::buildUdhaarReminders($this->pdo, $this->ctx);
        $this->assertCount(1, $reminders);
        $this->assertSame($yes['farmer_id'], $reminders[0]['farmer_id']);
        $this->assertStringContainsString('https://wa.me/', $reminders[0]['wa_url']);

        $campaigns = Automations::buildCropCampaigns($this->pdo, $this->ctx, 'Wheat');
        $this->assertCount(1, $campaigns);
        $this->assertSame($yes['farmer_id'], $campaigns[0]['farmer_id']);
        $this->assertNotSame($no['farmer_id'], $campaigns[0]['farmer_id']);
    }

    public function testDraftPosAreNeverSubmittedAndDashboardAlertsEndpointsWork(): void
    {
        $drafts = Automations::buildDraftPos($this->pdo, $this->ctx);
        $this->assertNotEmpty($drafts);

        $statuses = $this->pdo->query("SELECT DISTINCT status FROM purchase_orders WHERE shop_id = 'shop_1'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['draft'], $statuses);

        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $headers = ['Authorization' => "Bearer {$token}"];

        $dash = Router::handleForTest('GET', '/v1/dashboard', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $dash['status']);
        $this->assertSame(1, $dash['body']['near_expiry_count']);

        $alerts = Router::handleForTest('GET', '/v1/alerts', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $alerts['status']);
        $this->assertCount(1, $alerts['body']['near_expiry_batches']);

        $run = Router::handleForTest('POST', '/v1/automations/run', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $run['status']);
        $this->assertArrayHasKey('closing_summary', $run['body']);
    }
}
