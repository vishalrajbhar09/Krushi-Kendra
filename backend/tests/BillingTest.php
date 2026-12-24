<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Billing;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class BillingTest extends TestCase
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
            "INSERT INTO shops (shop_id, name, owner_name, gstin, licences_json, address, phone)
             VALUES ('shop_1', 'Krushi Kendra Agro Services', 'Kavya', '27AABCK1234F1Z5',
                     '{\"seed\":\"MH-SEED-01\",\"fertilizer\":\"MH-FERT-02\"}', 'Main Market Yard, Kheda', '9876500001')
             ON DUPLICATE KEY UPDATE gstin = VALUES(gstin), licences_json = VALUES(licences_json)"
        );
        $this->pdo->exec(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role)
             VALUES ('u_owner_1', 'shop_1', 'owner', '" . Auth::hashPassword('secret') . "', 'Kavya', 'owner')"
        );
        $this->pdo->exec(
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price, crop_tags)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.05, 270.00, 265.00, 'wheat,urea')"
        );
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate) VALUES
             ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+90 days')) . "', 10, 270.00, 235.00),
             ('shop_1', 'b_exp', 'p_1', 'B-OLD', '" . date('Y-m-d', strtotime('-5 days')) . "', 15, 270.00, 235.00)"
        );
        $this->pdo->exec(
            "INSERT INTO farmers (shop_id, farmer_id, name, mobile, village, credit_limit, udhaar_balance, credit_hold, consent_whatsapp)
             VALUES ('shop_1', 'f_1', 'Sita Devi', '9811122334', 'Pipalgaon', 5000.00, 0.00, 0, 1)"
        );

        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    private function scalar(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleBill(
        int $qty = 2,
        float $rate = 265.0,
        float $gstRate = 0.05,
        ?string $batchId = 'b_1',
        ?string $clientBillId = null,
        ?string $farmerId = 'f_1',
        float $udhaar = 0.0,
    ): array {
        $total = round($qty * $rate * (1 + $gstRate), 2);
        $cash = round($total - $udhaar, 2);
        $splits = [];
        if ($cash > 0) {
            $splits[] = ['mode' => 'cash', 'amount' => $cash];
        }
        if ($udhaar > 0) {
            $splits[] = ['mode' => 'udhaar', 'amount' => $udhaar];
        }
        $item = [
            'product_id' => 'p_1',
            'qty' => $qty,
            'rate' => $rate,
            'gst_rate' => $gstRate,
        ];
        if ($batchId !== null) {
            $item['batch_id'] = $batchId;
        }
        return [
            'client_bill_id' => $clientBillId ?? ('c1-' . bin2hex(random_bytes(4))),
            'counter_id' => 'c1',
            'farmer_id' => $farmerId,
            'payment' => ['mode' => 'split', 'splits' => $splits],
            'items' => [$item],
        ];
    }

    public function testBillDeductsBatchesWritesMovementsAndGst(): void
    {
        $req = $this->sampleBill(qty: 2, rate: 265, gstRate: 0.05, clientBillId: 'c1-enriched-1');
        $res = Billing::create($this->pdo, $this->ctx, $req, 'k1');
        $this->assertEquals(556.5, $res['total']);
        $this->assertEquals(26.5, $res['gst_total']);
        $this->assertSame(8, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'"));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM stock_movements WHERE type = 'sale'"));
        $this->assertSame('27AABCK1234F1Z5', $res['print_payload']['a4']['shop']['gstin']);
        $this->assertNotEmpty($res['print_payload']['thermal_80mm']['lines']);

        $outboxJson = (string) $this->scalar("SELECT payload_json FROM outbox_events WHERE event_type = 'bill.created' ORDER BY event_id DESC LIMIT 1");
        $outbox = json_decode($outboxJson, true);
        $this->assertIsArray($outbox);
        $this->assertSame($res['bill_id'], $outbox['bill_id']);
        $this->assertSame($res['bill_no'], $outbox['bill_no']);
        $this->assertEquals(556.5, $outbox['total']);
        $this->assertEquals(26.5, $outbox['gst_total']);
        $this->assertSame('f_1', $outbox['farmer_id']);
        $this->assertSame('c1-enriched-1', $outbox['client_bill_id']);
        $this->assertArrayHasKey('billed_at', $outbox);
        $this->assertEquals(556.5, $outbox['payment']['cash'] + $outbox['payment']['upi'] + $outbox['payment']['card'] + $outbox['payment']['udhaar']);
        $this->assertEquals(['credit_limit' => 5000.0, 'udhaar_balance' => 0.0], $outbox['credit_snapshot']);
        $this->assertCount(1, $outbox['lines']);
        $this->assertSame('Urea 45 kg', $outbox['lines'][0]['product_name']);
        $this->assertSame('Fertilizers', $outbox['lines'][0]['category']);
        $this->assertSame('Krushi Urea', $outbox['lines'][0]['brand']);
        $this->assertSame(2, $outbox['lines'][0]['qty']);
        $this->assertEquals(556.5, $outbox['lines'][0]['amount']);
    }

    public function testExplicitExpiredBatchRejected(): void
    {
        try {
            Billing::create($this->pdo, $this->ctx, $this->sampleBill(qty: 1, batchId: 'b_exp'), 'k_exp');
            $this->fail('Expected AppException expired_batch');
        } catch (AppException $e) {
            $this->assertSame('expired_batch', $e->code);
            $this->assertSame(422, $e->status);
        }
        $this->assertSame(15, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_exp'"));
    }

    public function testConcurrentBillsNeverOversellBatch(): void
    {
        $this->pdo->exec("UPDATE batches SET qty_on_hand = 1 WHERE batch_id = 'b_1'");

        $script = <<<'PHP'
require '/var/www/html/backend/src/autoload.php';
use KrushiKendra\{AppException, Config, Database, ShopContext};
use KrushiKendra\Domain\Billing;
$cfg = Config::fromEnv($_ENV + $_SERVER + [
    'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
    'DB_PORT' => getenv('DB_PORT') ?: '3306',
    'DB_NAME' => getenv('DB_NAME') ?: 'krushi_kendra',
    'DB_USER' => getenv('DB_USER') ?: 'kk_user',
    'DB_PASS' => getenv('DB_PASS') ?: 'kk_pass',
    'APP_SECRET' => getenv('APP_SECRET') ?: 'dev-secret-krushi-kendra-2026',
    'DEMO_MODE' => 'true',
]);
$pdo = (new Database($cfg))->pdo();
$ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
$key = $argv[1];
$req = [
    'client_bill_id' => 'race-' . $key,
    'counter_id' => $key,
    'farmer_id' => 'f_1',
    'payment' => ['mode' => 'cash', 'splits' => [['mode' => 'cash', 'amount' => 278.25]]],
    'items' => [['product_id' => 'p_1', 'qty' => 1, 'rate' => 265, 'gst_rate' => 0.05]],
];
try {
    Billing::create($pdo, $ctx, $req, $key);
    echo "OK\n";
} catch (AppException $e) {
    echo "ERR:" . $e->code . "\n";
}
PHP;

        $tmp = tempnam(sys_get_temp_dir(), 'kk_race_');
        file_put_contents($tmp, "<?php\n" . $script);

        $p1 = proc_open("php {$tmp} c1", [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
        $p2 = proc_open("php {$tmp} c2", [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);

        $out1 = trim((string) stream_get_contents($pipes1[1]));
        $out2 = trim((string) stream_get_contents($pipes2[1]));
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        proc_close($p1);
        proc_close($p2);
        @unlink($tmp);

        $outcomes = [$out1, $out2];
        sort($outcomes);
        $this->assertSame(['ERR:out_of_stock', 'OK'], $outcomes);
        $this->assertSame(0, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'"));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM bills WHERE shop_id = 'shop_1'"));
    }

    public function testEditDeleteAndFullReturnReverseStockAndUdhaar(): void
    {
        // Create split bill with 300 Udhaar
        $bill = Billing::create(
            $this->pdo,
            $this->ctx,
            $this->sampleBill(qty: 2, rate: 265, gstRate: 0.05, udhaar: 300.0),
            'k_create'
        );
        $billId = $bill['bill_id'];
        $this->assertSame(8, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'"));
        $this->assertEquals(300.0, (float) $this->scalar("SELECT udhaar_balance FROM farmers WHERE farmer_id = 'f_1'"));

        // Edit bill to qty=3 (deducts 1 more -> 7 left) and udhaar=400
        $edited = Billing::edit(
            $this->pdo,
            $this->ctx,
            $billId,
            $this->sampleBill(qty: 3, rate: 265, gstRate: 0.05, udhaar: 400.0)
        );
        $this->assertEquals(834.75, $edited['total']);
        $this->assertSame(7, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'"));
        $this->assertEquals(400.0, (float) $this->scalar("SELECT udhaar_balance FROM farmers WHERE farmer_id = 'f_1'"));

        // Full return reverses stock back to 10 and Udhaar back to 0
        $ret = Billing::returnBill($this->pdo, $this->ctx, $billId, [], 'k_ret');
        $this->assertSame('returned', $ret['status']);
        $this->assertSame(10, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'"));
        $this->assertEquals(0.0, (float) $this->scalar("SELECT udhaar_balance FROM farmers WHERE farmer_id = 'f_1'"));

        // Delete a second active bill also reverses stock and Udhaar
        $bill2 = Billing::create(
            $this->pdo,
            $this->ctx,
            $this->sampleBill(qty: 2, rate: 265, gstRate: 0.05, udhaar: 200.0),
            'k_create2'
        );
        $this->assertSame(8, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'"));
        $del = Billing::delete($this->pdo, $this->ctx, $bill2['bill_id']);
        $this->assertSame('deleted', $del['status']);
        $this->assertSame(10, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'"));
        $this->assertEquals(0.0, (float) $this->scalar("SELECT udhaar_balance FROM farmers WHERE farmer_id = 'f_1'"));
    }

    public function testBillEndpointsRequireIdempotencyKeyAndReturnPrintPayload(): void
    {
        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $headers = ['Authorization' => "Bearer {$token}"];

        $missingKey = Router::handleForTest('POST', '/v1/bills', $this->pdo, $this->config, $this->sampleBill(), $headers);
        $this->assertSame(400, $missingKey['status']);
        $this->assertSame('idempotency_key_required', $missingKey['body']['error']['code']);

        $ok = Router::handleForTest(
            'POST',
            '/v1/bills',
            $this->pdo,
            $this->config,
            $this->sampleBill(),
            $headers + ['Idempotency-Key' => 'http-k1']
        );
        $this->assertSame(200, $ok['status']);
        $billId = $ok['body']['bill_id'];

        $printRes = Router::handleForTest('GET', "/v1/bills/{$billId}/print", $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $printRes['status']);
        $this->assertSame($ok['body']['bill_no'], $printRes['body']['a4']['bill_no']);
    }
}
