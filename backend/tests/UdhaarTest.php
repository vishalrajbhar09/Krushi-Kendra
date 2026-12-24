<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Billing;
use KrushiKendra\Domain\Crm;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class UdhaarTest extends TestCase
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
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.05, 270.00, 265.00)"
        );
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+90 days')) . "', 50, 270.00, 235.00)"
        );
        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleBill(string $farmerId, float $udhaar): array
    {
        // 4 bags * 265 * 1.05 = 1113.00 total
        $total = 1113.00;
        $cash = round($total - $udhaar, 2);
        $splits = [];
        if ($cash > 0) {
            $splits[] = ['mode' => 'cash', 'amount' => $cash];
        }
        if ($udhaar > 0) {
            $splits[] = ['mode' => 'udhaar', 'amount' => $udhaar];
        }
        return [
            'client_bill_id' => 'ud-' . bin2hex(random_bytes(4)),
            'counter_id' => 'c1',
            'farmer_id' => $farmerId,
            'payment' => ['mode' => 'split', 'splits' => $splits],
            'items' => [['product_id' => 'p_1', 'batch_id' => 'b_1', 'qty' => 4, 'rate' => 265, 'gst_rate' => 0.05]],
        ];
    }

    public function testCreditHoldBlocksBillAndRepaymentRestoresLimit(): void
    {
        $f = Crm::createFarmer($this->pdo, $this->ctx, [
            'name' => 'Rameshwar',
            'mobile' => '9876543210',
            'village' => 'Kheda',
            'credit_limit' => 1000,
            'consent_whatsapp' => 1,
        ]);

        Billing::create($this->pdo, $this->ctx, $this->sampleBill($f['farmer_id'], 800), 'k1');

        try {
            Billing::create($this->pdo, $this->ctx, $this->sampleBill($f['farmer_id'], 300), 'k2');
            $this->fail('Expected AppException credit_hold');
        } catch (AppException $e) {
            $this->assertSame('credit_hold', $e->code);
            $this->assertSame(409, $e->status);
        }

        $repay = Crm::recordRepayment($this->pdo, $this->ctx, $f['farmer_id'], 500, 'cash');
        $this->assertEquals(300.0, $repay['udhaar_balance']);
        $this->assertSame(0, $repay['credit_hold']);

        $this->assertEquals(400.0, Crm::checkCreditLimit($this->pdo, $this->ctx, $f['farmer_id'], 300));
        $this->assertEquals(0.0, Crm::checkCreditLimit($this->pdo, $this->ctx, $f['farmer_id'], 700));

        $ok = Billing::create($this->pdo, $this->ctx, $this->sampleBill($f['farmer_id'], 300), 'k3');
        $this->assertEquals(300.0, $ok['udhaar_added']);
        $this->assertEquals(400.0, $ok['remaining_credit_limit']);
    }

    public function testQueueReminderRequiresConsentAndWritesOutboxEvent(): void
    {
        $noConsent = Crm::createFarmer($this->pdo, $this->ctx, [
            'name' => 'Mahesh',
            'mobile' => '9822244556',
            'credit_limit' => 3000,
            'consent_whatsapp' => 0,
        ]);
        Billing::create($this->pdo, $this->ctx, $this->sampleBill($noConsent['farmer_id'], 400), 'k_nc');

        try {
            Crm::queueReminder($this->pdo, $this->ctx, $noConsent['farmer_id']);
            $this->fail('Expected AppException consent_required');
        } catch (AppException $e) {
            $this->assertSame('consent_required', $e->code);
            $this->assertSame(422, $e->status);
        }

        $consented = Crm::createFarmer($this->pdo, $this->ctx, [
            'name' => 'Sita Devi',
            'mobile' => '9811122334',
            'credit_limit' => 5000,
            'consent_whatsapp' => 1,
        ]);
        Billing::create($this->pdo, $this->ctx, $this->sampleBill($consented['farmer_id'], 600), 'k_c');

        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $res = Router::handleForTest(
            'POST',
            "/v1/udhaar/{$consented['farmer_id']}/reminder",
            $this->pdo,
            $this->config,
            [],
            ['Authorization' => "Bearer {$token}"]
        );
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString('https://wa.me/', $res['body']['wa_url']);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM outbox_events WHERE event_type = 'udhaar.reminder'")->fetchColumn()
        );
    }
}
