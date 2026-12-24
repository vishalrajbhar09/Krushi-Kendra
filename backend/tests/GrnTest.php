<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Procurement;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class GrnTest extends TestCase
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
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price, reorder_level)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.05, 270.00, 265.00, 20)"
        );
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+90 days')) . "', 5, 270.00, 235.00)"
        );
        $this->pdo->exec(
            "INSERT INTO suppliers (shop_id, supplier_id, name, is_company_depot, phone) VALUES
             ('shop_1', 'sup_depot', 'Company Direct Depot', 1, '1800112233'),
             ('shop_1', 'sup_comp', 'GreenField Traders', 0, '9890044556')"
        );
        $this->pdo->exec(
            "INSERT INTO supplier_quotes (quote_id, shop_id, supplier_id, product_id, brand, unit_price, moq, freight, delivery_days, scheme_note) VALUES
             ('q_1', 'shop_1', 'sup_depot', 'p_1', 'Krushi Urea', 240.00, 10, 400.00, 2, 'Depot direct'),
             ('q_2', 'shop_1', 'sup_comp', 'p_1', 'fieldPRO', 230.00, 20, 200.00, 3, 'Lower landed cost')"
        );

        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    private function qty(string $productId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(qty_on_hand), 0) FROM batches WHERE shop_id = 'shop_1' AND product_id = ? AND expiry_date > CURDATE()"
        );
        $stmt->execute([$productId]);
        return (int) $stmt->fetchColumn();
    }

    public function testGrnAddsStockOnlyAfterBatchExpiryVerification(): void
    {
        $po = Procurement::createPo($this->pdo, $this->ctx, [
            'supplier_id' => 'sup_depot',
            'status' => 'submitted',
            'lines' => [['product_id' => 'p_1', 'ordered_qty' => 10, 'unit_price' => 235.00]],
        ]);

        $before = $this->qty('p_1');
        try {
            Procurement::receiveGrn($this->pdo, $this->ctx, [
                'po_id' => $po['po_id'],
                'lines' => [['product_id' => 'p_1', 'batch_no' => 'B9', 'expiry_date' => '', 'received_qty' => 10]],
            ]);
            $this->fail('Expected AppException invalid_grn_line');
        } catch (AppException $e) {
            $this->assertSame('invalid_grn_line', $e->code);
            $this->assertSame(422, $e->status);
        }
        $this->assertSame($before, $this->qty('p_1'));

        $res = Procurement::receiveGrn($this->pdo, $this->ctx, [
            'po_id' => $po['po_id'],
            'lines' => [[
                'product_id' => 'p_1',
                'batch_no' => 'B9',
                'expiry_date' => date('Y-m-d', strtotime('+180 days')),
                'received_qty' => 10,
                'mrp' => 270.00,
                'unit_cost' => 235.00,
            ]],
        ]);
        $this->assertSame(1, $res['batches_added']);
        $this->assertSame($before + 10, $this->qty('p_1'));
        $this->assertSame('received', $this->pdo->query("SELECT status FROM purchase_orders WHERE po_id = '{$po['po_id']}'")->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM outbox_events WHERE event_type = 'grn.received'")->fetchColumn());
    }

    public function testSuggestionsNeverCreatePo(): void
    {
        $suggestions = Procurement::suggestPurchases($this->pdo, $this->ctx);
        $this->assertNotEmpty($suggestions);
        $this->assertSame('p_1', $suggestions[0]['product_id']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM purchase_orders")->fetchColumn());
    }

    public function testCompareSuppliersIsNeutralAndIncludesAllBrands(): void
    {
        $quotes = Procurement::compareSuppliers($this->pdo, $this->ctx, 'p_1');
        $this->assertCount(2, $quotes);
        // sup_comp has landed 230 + 200/20 = 240; sup_depot has 240 + 400/10 = 280
        $this->assertSame('sup_comp', $quotes[0]['supplier_id']);
        $this->assertEquals(240.0, $quotes[0]['landed_cost']);
        $this->assertFalse($quotes[0]['is_company_depot']);
        $this->assertTrue($quotes[1]['is_company_depot']);
    }

    public function testProcurementEndpointsWorkAndGrnHonorsIdempotencyKey(): void
    {
        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $headers = ['Authorization' => "Bearer {$token}"];

        $sugRes = Router::handleForTest('GET', '/v1/suggestions/purchase', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $sugRes['status']);
        $this->assertNotEmpty($sugRes['body']['items']);

        $poRes = Router::handleForTest('POST', '/v1/purchase-orders', $this->pdo, $this->config, [
            'supplier_id' => 'sup_comp',
            'lines' => [['product_id' => 'p_1', 'ordered_qty' => 20, 'unit_price' => 230.00]],
        ], $headers);
        $this->assertSame(201, $poRes['status']);
        $poId = $poRes['body']['po_id'];

        $grnBody = [
            'po_id' => $poId,
            'lines' => [[
                'product_id' => 'p_1',
                'batch_no' => 'B-GRN-1',
                'expiry_date' => date('Y-m-d', strtotime('+200 days')),
                'received_qty' => 20,
                'mrp' => 270.00,
                'unit_cost' => 230.00,
            ]],
        ];

        $g1 = Router::handleForTest('POST', '/v1/grn', $this->pdo, $this->config, $grnBody, $headers + ['Idempotency-Key' => 'grn-k1']);
        $g2 = Router::handleForTest('POST', '/v1/grn', $this->pdo, $this->config, $grnBody, $headers + ['Idempotency-Key' => 'grn-k1']);
        $this->assertSame(200, $g1['status']);
        $this->assertSame($g1['body']['grn_id'], $g2['body']['grn_id']);
        $this->assertSame(25, $this->qty('p_1'));
    }
}
