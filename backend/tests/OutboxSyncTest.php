<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Billing;
use KrushiKendra\Domain\Crm;
use KrushiKendra\Domain\MiniStore;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class OutboxSyncTest extends TestCase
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
            "INSERT INTO shops (shop_id, name, owner_name, gstin) VALUES
             ('shop_1', 'Krushi Kendra', 'Kavya', '27AABCK1234F1Z5'),
             ('shop_2', 'Other Shop', 'Other', '27OTHER1234F1Z5')
             ON DUPLICATE KEY UPDATE name = VALUES(name)"
        );
        $this->pdo->exec(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role) VALUES
             ('u_owner_1', 'shop_1', 'owner', '" . Auth::hashPassword('secret') . "', 'Kavya', 'owner'),
             ('u_owner_2', 'shop_2', 'owner2', '" . Auth::hashPassword('secret') . "', 'Other', 'owner')"
        );
        $this->pdo->exec(
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.05, 270.00, 265.00)"
        );
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+90 days')) . "', 20, 270.00, 235.00)"
        );
        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    public function testRepaymentEmitsUdhaarRepaymentEvent(): void
    {
        $f = Crm::createFarmer($this->pdo, $this->ctx, [
            'name' => 'Rameshwar',
            'credit_limit' => 5000,
            'udhaar_balance' => 1200,
        ]);

        $after = Crm::recordRepayment($this->pdo, $this->ctx, $f['farmer_id'], 450, 'upi');
        $this->assertEquals(750.0, $after['udhaar_balance']);

        $json = (string) $this->pdo->query("SELECT payload_json FROM outbox_events WHERE event_type = 'udhaar.repayment' ORDER BY event_id DESC LIMIT 1")->fetchColumn();
        $payload = json_decode($json, true);
        $this->assertIsArray($payload);
        $this->assertSame($f['farmer_id'], $payload['farmer_id']);
        $this->assertEquals(450.0, $payload['amount']);
        $this->assertSame('upi', $payload['mode']);
        $this->assertEquals(750.0, $payload['balance_after']);
        $this->assertArrayHasKey('at', $payload);
    }

    public function testMiniStoreOrderEmitsEventOnCreateAndAdvance(): void
    {
        $order = MiniStore::createOrder($this->pdo, $this->ctx, [
            'farmer_name' => 'Sita Devi',
            'items' => [['product_id' => 'p_1', 'qty' => 2, 'price' => 265]],
        ]);
        MiniStore::advanceStep($this->pdo, $this->ctx, $order['order_id']);

        $rows = $this->pdo->query("SELECT payload_json FROM outbox_events WHERE event_type = 'mini_store.order' ORDER BY event_id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $rows);
        $p1 = json_decode((string) $rows[0], true);
        $p2 = json_decode((string) $rows[1], true);
        $this->assertSame(1, $p1['step']);
        $this->assertSame(2, $p2['step']);
        $this->assertSame('Sita Devi', $p2['farmer_name']);
    }

    public function testAckMarksOnlyOwnShopEventsDone(): void
    {
        $this->pdo->exec("INSERT INTO outbox_events (shop_id, event_type, payload_json, status) VALUES
            ('shop_1', 'bill.created', '{}', 'draft_ready'),
            ('shop_1', 'udhaar.repayment', '{}', 'pending'),
            ('shop_2', 'bill.created', '{}', 'pending')");
        $id1 = (int) $this->pdo->query("SELECT event_id FROM outbox_events WHERE shop_id = 'shop_1' ORDER BY event_id ASC LIMIT 1")->fetchColumn();
        $id2 = (int) $this->pdo->query("SELECT event_id FROM outbox_events WHERE shop_id = 'shop_1' ORDER BY event_id DESC LIMIT 1")->fetchColumn();
        $otherId = (int) $this->pdo->query("SELECT event_id FROM outbox_events WHERE shop_id = 'shop_2' LIMIT 1")->fetchColumn();

        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $headers = ['Authorization' => "Bearer {$token}"];

        $res = Router::handleForTest('POST', '/v1/outbox/ack', $this->pdo, $this->config, [
            'event_ids' => [$id1, $id2, $otherId, 99999999],
        ], $headers);
        $this->assertSame(200, $res['status']);
        $this->assertSame(2, $res['body']['acked']);
        $this->assertSame('done', $this->pdo->query("SELECT status FROM outbox_events WHERE event_id = {$id1}")->fetchColumn());
        $this->assertSame('pending', $this->pdo->query("SELECT status FROM outbox_events WHERE event_id = {$otherId}")->fetchColumn());

        $tooMany = Router::handleForTest('POST', '/v1/outbox/ack', $this->pdo, $this->config, [
            'event_ids' => range(1, 101),
        ], $headers);
        $this->assertSame(422, $tooMany['status']);
        $this->assertSame('invalid_event_ids', $tooMany['body']['error']['code']);
    }

    public function testEnrichedPayloadStillIdempotentOnReplay(): void
    {
        $req = [
            'client_bill_id' => 'enriched-replay-1',
            'counter_id' => 'c1',
            'payment' => ['mode' => 'cash', 'splits' => [['mode' => 'cash', 'amount' => 556.5]]],
            'items' => [['product_id' => 'p_1', 'batch_id' => 'b_1', 'qty' => 2, 'rate' => 265, 'gst_rate' => 0.05]],
        ];

        $r1 = Billing::create($this->pdo, $this->ctx, $req, 'ek1');
        $r2 = Billing::create($this->pdo, $this->ctx, $req, 'ek2');
        $this->assertSame($r1['bill_id'], $r2['bill_id']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM outbox_events WHERE shop_id = 'shop_1' AND event_type = 'bill.created'")->fetchColumn());
    }
}
