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

final class FefoTest extends TestCase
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
            "INSERT IGNORE INTO shops (shop_id, name, owner_name, gstin) VALUES ('shop_1', 'Krushi Kendra', 'Kavya', '27AABCK1234F1Z5')"
        );
        $this->pdo->exec(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role) VALUES ('u_owner_1', 'shop_1', 'owner', '" . Auth::hashPassword('secret') . "', 'Kavya', 'owner')"
        );
        $this->pdo->exec(
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price, crop_tags)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.05, 270.00, 265.00, 'wheat,urea')"
        );

        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    /**
     * @param array<string, string> $map batch_id => "YYYY-MM-DD:qty"
     */
    private function seedBatches(array $map, string $productId = 'p_1', string $shopId = 'shop_1'): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES (?, ?, ?, ?, ?, ?, 270.00, 235.00)"
        );
        foreach ($map as $batchId => $spec) {
            [$date, $qty] = explode(':', $spec);
            $stmt->execute([$shopId, $batchId, $productId, strtoupper($batchId), $date, (int) $qty]);
        }
    }

    public function testFefoPicksEarliestUnexpiredAndSkipsExpired(): void
    {
        $this->seedBatches([
            'b_exp' => '2020-01-01:10',
            'b_soon' => '2026-12-30:3',
            'b_later' => '2027-06-30:20',
        ]);

        $alloc = Inventory::allocateFefo($this->pdo, $this->ctx, 'p_1', 5, '2026-12-23');
        $this->assertSame(
            [['b_soon', 3], ['b_later', 2]],
            array_map(static fn (array $a): array => [$a['batch_id'], $a['qty']], $alloc)
        );
    }

    public function testFefoRejectsWhenOnlyExpiredOrInsufficientStockRemains(): void
    {
        $this->seedBatches([
            'b_exp' => '2026-12-23:50',
            'b_ok' => '2027-03-01:4',
        ]);

        try {
            Inventory::allocateFefo($this->pdo, $this->ctx, 'p_1', 5, '2026-12-23');
            $this->fail('Expected AppException out_of_stock');
        } catch (AppException $e) {
            $this->assertSame('out_of_stock', $e->code);
            $this->assertSame(422, $e->status);
        }
    }

    public function testNearExpiryBatchesExcludesExpiredAndRespects45DayWindow(): void
    {
        $today = date('Y-m-d');
        $expired = date('Y-m-d', strtotime('-1 day'));
        $in10 = date('Y-m-d', strtotime('+10 days'));
        $in45 = date('Y-m-d', strtotime('+45 days'));
        $in60 = date('Y-m-d', strtotime('+60 days'));

        $this->seedBatches([
            'b_exp' => "{$expired}:5",
            'b_10' => "{$in10}:4",
            'b_45' => "{$in45}:7",
            'b_60' => "{$in60}:20",
        ]);

        $near = Inventory::nearExpiryBatches($this->pdo, $this->ctx, 45, $today);
        $this->assertSame(['b_10', 'b_45'], array_column($near, 'batch_id'));
    }

    public function testSearchProductsSupportsFulltextBarcodeCategoryAndCursor(): void
    {
        $this->pdo->exec(
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price, crop_tags) VALUES
             ('shop_1', 'p_2', 'DAP 50 kg', 'fieldPRO', 'Fertilizers', 'DAP50', '8901000000028', 0.05, 1360.00, 1350.00, 'wheat,dap'),
             ('shop_1', 'p_3', 'Tomato Hybrid Seed', 'Krushi Seeds', 'Seeds', 'TOM10G', '8901000000042', 0.00, 500.00, 480.00, 'tomato,rabi'),
             ('shop_2', 'p_other', 'Urea Other Shop', 'BrandX', 'Fertilizers', 'UREA-OTHER', '8909999999999', 0.05, 270.00, 265.00, 'urea')"
        );
        $this->seedBatches(['b_1' => date('Y-m-d', strtotime('+90 days')) . ':15'], 'p_1', 'shop_1');
        $this->seedBatches(['b_2' => date('Y-m-d', strtotime('+90 days')) . ':10'], 'p_2', 'shop_1');
        $this->seedBatches(['b_3' => date('Y-m-d', strtotime('+90 days')) . ':8'], 'p_3', 'shop_1');

        // Tenant isolation + cursor pagination
        $page1 = Inventory::searchProducts($this->pdo, $this->ctx, null, null, null, 2);
        $this->assertCount(2, $page1['items']);
        $this->assertTrue($page1['has_more']);
        $this->assertNotNull($page1['next_cursor']);

        $page2 = Inventory::searchProducts($this->pdo, $this->ctx, null, null, $page1['next_cursor'], 2);
        $this->assertCount(1, $page2['items']);
        $this->assertFalse($page2['has_more']);

        // Barcode search via HTTP router
        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $res = Router::handleForTest(
            'GET',
            '/v1/products',
            $this->pdo,
            $this->config,
            [],
            ['Authorization' => "Bearer {$token}"],
            ['q' => '8901000000028']
        );
        $this->assertSame(200, $res['status']);
        $this->assertCount(1, $res['body']['items']);
        $this->assertSame('p_2', $res['body']['items'][0]['product_id']);
    }
}
