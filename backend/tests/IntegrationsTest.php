<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Assistant;
use KrushiKendra\Domain\Billing;
use KrushiKendra\Domain\Crm;
use KrushiKendra\Domain\Integrations;
use KrushiKendra\Jobs;
use KrushiKendra\PrintForms;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IntegrationsTest extends TestCase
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
            "INSERT INTO shops (shop_id, name, owner_name, gstin, licences_json)
             VALUES ('shop_1', 'Krushi Kendra Agro', 'Kavya', '27AABCK1234F1Z5', '{\"seed\":\"MH-SEED-01\"}')
             ON DUPLICATE KEY UPDATE name = VALUES(name), gstin = VALUES(gstin), licences_json = VALUES(licences_json)"
        );
        $this->pdo->exec(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role)
             VALUES ('u_owner_1', 'shop_1', 'owner', '" . Auth::hashPassword('secret') . "', 'Kavya', 'owner')"
        );
        $this->pdo->exec(
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price, crop_tags)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.05, 270.00, 265.00, 'urea,wheat')"
        );
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+25 days')) . "', 40, 270.00, 235.00)"
        );

        Crm::createFarmer($this->pdo, new ShopContext('shop_1', 'u_owner_1', 'owner'), [
            'name' => 'Rameshwar Yadav',
            'mobile' => '9876543210',
            'village' => 'Kheda',
            'preferred_language' => 'hi',
            'credit_limit' => 5000,
            'udhaar_balance' => 1200,
            'consent_whatsapp' => 1,
        ]);

        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    public function testAnswerEnquiryReturnsStockAndUdhaarCards(): void
    {
        $r = Assistant::answerEnquiry($this->pdo, $this->ctx, 'Urea stock', 'en');
        $this->assertFalse($r['stale']);
        $this->assertNotEmpty($r['cards']);
        $this->assertSame('stock', $r['cards'][0]['type']);
        $this->assertSame(40, $r['cards'][0]['stock_qty']);

        $rHi = Assistant::answerEnquiry($this->pdo, $this->ctx, 'Rameshwar udhaar', 'hi');
        $this->assertNotEmpty($rHi['cards']);
        $this->assertSame('udhaar', $rHi['cards'][0]['type']);
        $this->assertEquals(1200.0, $rHi['cards'][0]['udhaar_balance']);

        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $httpRes = Router::handleForTest(
            'POST',
            '/v1/assistant/query',
            $this->pdo,
            $this->config,
            ['question' => 'Near expiry', 'lang' => 'en'],
            ['Authorization' => "Bearer {$token}"]
        );
        $this->assertSame(200, $httpRes['status']);
        $this->assertSame('expiry', $httpRes['body']['cards'][0]['type']);
    }

    public function testWhatsappDraftAndPrintHtmlAndOutboxFailureIsolation(): void
    {
        $farmerId = (string) $this->pdo->query("SELECT farmer_id FROM farmers WHERE shop_id = 'shop_1' LIMIT 1")->fetchColumn();
        $bill = Billing::create($this->pdo, $this->ctx, [
            'client_bill_id' => 'wa-bill-1',
            'farmer_id' => $farmerId,
            'payment' => ['mode' => 'cash', 'splits' => [['mode' => 'cash', 'amount' => 556.5]]],
            'items' => [['product_id' => 'p_1', 'batch_id' => 'b_1', 'qty' => 2, 'rate' => 265, 'gst_rate' => 0.05]],
        ], 'wa-k1');

        $draft = Integrations::buildBillDraft($this->pdo, $this->ctx, $bill['bill_id']);
        $this->assertStringContainsString('https://wa.me/919876543210?text=', $draft['wa_url']);
        $this->assertStringContainsString($bill['bill_no'], $draft['text']);
        $this->assertStringContainsString('27AABCK1234F1Z5', $draft['pdf_html']);

        $a4 = PrintForms::renderA4Invoice($this->pdo, $this->ctx, $bill['bill_id']);
        $slip = PrintForms::render80mmSlip($this->pdo, $this->ctx, $bill['bill_id']);
        $this->assertStringContainsString('MH-SEED-01', $a4);
        $this->assertStringContainsString('80mm', $slip);

        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $draftHttp = Router::handleForTest(
            'GET',
            "/v1/bills/{$bill['bill_id']}/whatsapp-draft",
            $this->pdo,
            $this->config,
            [],
            ['Authorization' => "Bearer {$token}"]
        );
        $this->assertSame(200, $draftHttp['status']);
        $this->assertSame($draft['wa_url'], $draftHttp['body']['wa_url']);

        // Simulate outbox draft failure: bill remains committed, outbox row records failed & attempts=1
        $eventId = Jobs::outboxEnqueue($this->pdo, $this->ctx, 'bill.whatsapp', ['bill_id' => $bill['bill_id']]);
        $res = Integrations::prepareOutboxDraft($this->pdo, $this->ctx, $eventId, static function (): void {
            throw new RuntimeException('Draft adapter unavailable');
        });
        $this->assertSame('failed', $res['status']);
        $this->assertSame(1, $res['attempts']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM bills WHERE bill_id = '{$bill['bill_id']}' AND status = 'active'")->fetchColumn());
    }
}
