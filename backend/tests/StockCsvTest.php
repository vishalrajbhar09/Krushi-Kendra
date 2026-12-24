<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Inventory;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class StockCsvTest extends TestCase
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
             VALUES ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+90 days')) . "', 10, 270.00, 235.00)"
        );

        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    private function scalar(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    public function testAdjustmentRequiresReasonAndWritesAudit(): void
    {
        try {
            Inventory::adjustStock($this->pdo, $this->ctx, ['batch_id' => 'b_1', 'delta_qty' => -2, 'reason' => '']);
            $this->fail('Expected AppException reason_required');
        } catch (AppException $e) {
            $this->assertSame('reason_required', $e->code);
            $this->assertSame(422, $e->status);
        }

        try {
            Inventory::adjustStock($this->pdo, $this->ctx, ['batch_id' => 'b_1', 'delta_qty' => -2, 'reason' => 'bad']);
            $this->fail('Expected AppException reason_required for <5 chars');
        } catch (AppException $e) {
            $this->assertSame('reason_required', $e->code);
        }

        $r = Inventory::adjustStock($this->pdo, $this->ctx, [
            'batch_id' => 'b_1',
            'delta_qty' => -2,
            'reason' => 'leakage',
        ]);
        $this->assertSame(8, $r['qty_on_hand']);
        $this->assertSame('leakage', $this->scalar("SELECT reason FROM audit_log WHERE action = 'adjustment'"));
        $this->assertSame('u_owner_1', $this->scalar("SELECT actor_id FROM audit_log WHERE action = 'adjustment'"));
        $this->assertSame(-2, (int) $this->scalar("SELECT qty_delta FROM stock_movements WHERE type = 'adjustment'"));
    }

    public function testCsvImportIsTransactional(): void
    {
        $future = date('Y-m-d', strtotime('+180 days'));
        $expired = date('Y-m-d', strtotime('-2 days'));
        $csv = "name,category,sku,barcode,gst_rate,batch_no,expiry_date,qty,mrp,purchase_rate\n"
            . "Cotton Hybrid Seed,Seeds,COT-1,8901000000901,0.00,B-C1,{$future},25,850,700\n"
            . "Expired Spray,Pesticides,EXP-1,8901000000902,0.18,B-E1,{$expired},10,400,300\n";

        $res = Inventory::importStockCsv($this->pdo, $this->ctx, $csv);
        $this->assertSame(0, $res['inserted']);
        $this->assertCount(1, $res['failed_rows']);
        $this->assertSame(3, $res['failed_rows'][0]['line']);

        // All-or-nothing: first valid row must NOT be inserted
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM products WHERE sku = 'COT-1'"));
    }

    public function testCsvImportAndOpeningStockAndTemplateEndpoints(): void
    {
        $future = date('Y-m-d', strtotime('+180 days'));
        $csv = "name,category,sku,barcode,gst_rate,batch_no,expiry_date,qty,mrp,purchase_rate\n"
            . "Cotton Hybrid Seed,Seeds,COT-1,8901000000901,0.00,B-C1,{$future},25,850,700\n"
            . "Zinc Sulphate 5kg,Fertilizers,ZINC-5,8901000000903,0.12,B-Z1,{$future},12,420,340\n";

        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $headers = ['Authorization' => "Bearer {$token}"];

        $tpl = Router::handleForTest('GET', '/v1/stock/template', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $tpl['status']);
        $this->assertStringStartsWith('name,category,sku,barcode', $tpl['body']['csv']);

        $imp = Router::handleForTest('POST', '/v1/stock/import-csv', $this->pdo, $this->config, ['csv' => $csv], $headers);
        $this->assertSame(200, $imp['status']);
        $this->assertSame(2, $imp['body']['inserted']);
        $this->assertSame([], $imp['body']['failed_rows']);
        $this->assertSame(25, (int) $this->scalar("SELECT qty_on_hand FROM batches WHERE batch_no = 'B-C1'"));

        $open = Router::handleForTest('POST', '/v1/stock/opening', $this->pdo, $this->config, [
            'product_id' => 'p_1',
            'batch_no' => 'B-OPEN-1',
            'expiry_date' => $future,
            'qty' => 15,
            'mrp' => 270,
            'purchase_rate' => 230,
        ], $headers);
        $this->assertSame(200, $open['status']);
        $this->assertSame(15, $open['body']['qty_on_hand']);
    }
}
