<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Billing;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class BillingIdempotencyTest extends TestCase
{
    private PDO $pdo;
    private ShopContext $ctx;

    protected function setUp(): void
    {
        $config = Config::fromEnv($_ENV + $_SERVER + [
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => getenv('DB_NAME') ?: 'krushi_kendra',
            'DB_USER' => getenv('DB_USER') ?: 'kk_user',
            'DB_PASS' => getenv('DB_PASS') ?: 'kk_pass',
            'APP_SECRET' => getenv('APP_SECRET') ?: 'dev-secret-krushi-kendra-2026',
            'DEMO_MODE' => 'true',
        ]);
        $this->pdo = (new Database($config))->pdo();
        Bootstrap::migrate($this->pdo);
        Bootstrap::resetDemoData($this->pdo);

        $this->pdo->exec(
            "INSERT IGNORE INTO shops (shop_id, name, owner_name, gstin) VALUES ('shop_1', 'Krushi Kendra', 'Kavya', '27AABCK1234F1Z5')"
        );
        $this->pdo->exec(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role)
             VALUES ('u_owner_1', 'shop_1', 'owner', '" . Auth::hashPassword('secret') . "', 'Kavya', 'owner')"
        );
        $this->pdo->exec(
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price, crop_tags)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.05, 270.00, 265.00, 'urea')"
        );
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+90 days')) . "', 20, 270.00, 235.00)"
        );
        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    /**
     * @return array<string, mixed>
     */
    private function billReq(string $clientBillId, int $qty = 2): array
    {
        $total = round($qty * 265.0 * 1.05, 2);
        return [
            'client_bill_id' => $clientBillId,
            'counter_id' => 'c1',
            'payment' => ['mode' => 'cash', 'splits' => [['mode' => 'cash', 'amount' => $total]]],
            'items' => [['product_id' => 'p_1', 'batch_id' => 'b_1', 'qty' => $qty, 'rate' => 265, 'gst_rate' => 0.05]],
        ];
    }

    public function testClientBillIdReplayIsIdempotent(): void
    {
        $req = $this->billReq('c1-offline-001', 2);
        $first = Billing::create($this->pdo, $this->ctx, $req, 'idem-1');
        $second = Billing::create($this->pdo, $this->ctx, $req, 'idem-2');

        $this->assertSame($first['bill_id'], $second['bill_id']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM bills WHERE shop_id = 'shop_1'")->fetchColumn());
        $this->assertSame(18, (int) $this->pdo->query("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'")->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM outbox_events WHERE shop_id = 'shop_1' AND event_type = 'bill.created'")->fetchColumn());
        $outbox = json_decode((string) $this->pdo->query("SELECT payload_json FROM outbox_events WHERE event_type = 'bill.created' LIMIT 1")->fetchColumn(), true);
        $this->assertSame('c1-offline-001', $outbox['client_bill_id']);
        $this->assertNull($outbox['credit_snapshot']);
        $this->assertCount(1, $outbox['lines']);
    }

    public function testIdempotencyKeyReplayReturnsStoredResponse(): void
    {
        $req = $this->billReq('c1-online-001', 3);
        $first = Billing::create($this->pdo, $this->ctx, $req, 'same-key-1');
        $second = Billing::create($this->pdo, $this->ctx, $req, 'same-key-1');

        $this->assertSame($first['bill_id'], $second['bill_id']);
        $this->assertSame($first['total'], $second['total']);
        $this->assertSame(17, (int) $this->pdo->query("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'")->fetchColumn());
    }

    public function testSameKeyDifferentBodyReturns422(): void
    {
        Billing::create($this->pdo, $this->ctx, $this->billReq('c1-a', 2), 'conflict-key');

        try {
            Billing::create($this->pdo, $this->ctx, $this->billReq('c1-b', 4), 'conflict-key');
            $this->fail('Expected AppException idempotency_conflict');
        } catch (AppException $e) {
            $this->assertSame('idempotency_conflict', $e->code);
            $this->assertSame(422, $e->status);
        }
    }
}
