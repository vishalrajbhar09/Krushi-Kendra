<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Http;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseTest extends TestCase
{
    private Database $db;
    private PDO $pdo;

    protected function setUp(): void
    {
        $config = Config::fromEnv($_ENV + $_SERVER + [
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => getenv('DB_NAME') ?: 'krushi_kendra',
            'DB_USER' => getenv('DB_USER') ?: 'kk_user',
            'DB_PASS' => getenv('DB_PASS') ?: 'kk_pass',
            'APP_SECRET' => getenv('APP_SECRET') ?: 'test-secret',
            'DEMO_MODE' => getenv('DEMO_MODE') ?: 'true',
        ]);
        $this->db = new Database($config);
        $this->pdo = $this->db->pdo();
    }

    public function testSchemaEnablesStockCheckAndIsIdempotent(): void
    {
        Bootstrap::migrate($this->pdo);
        Bootstrap::migrate($this->pdo); // safe to re-run

        $stmt = $this->pdo->query(
            "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'batches'"
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('InnoDB', $row['ENGINE'] ?? null);

        $this->pdo->exec("DELETE FROM batches WHERE batch_id = 'b_neg'");
        $this->expectException(PDOException::class);
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand) " .
            "VALUES ('shop_1', 'b_neg', 'p_1', 'B1', '2027-01-01', -1)"
        );
    }

    public function testTransactionRollsBackOnException(): void
    {
        Bootstrap::migrate($this->pdo);
        Bootstrap::resetDemoData($this->pdo);

        $this->pdo->exec(
            "INSERT IGNORE INTO shops (shop_id, name, owner_name, gstin) VALUES ('shop_1', 'Krushi Kendra', 'Kavya', '27AABCU9603R1ZM')"
        );

        try {
            $this->db->transaction(function (PDO $pdo): void {
                $pdo->exec(
                    "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price) " .
                    "VALUES ('shop_1', 'p_rollback', 'Test Seed', 'BrandA', 'Seeds', 'SKU-RB', '8901234560001', 0.05, 100.00, 95.00)"
                );
                throw new RuntimeException('Simulated failure');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated failure', $e->getMessage());
        }

        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM products WHERE product_id = 'p_rollback'")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testResetDemoDataPreservesShopsRow(): void
    {
        Bootstrap::migrate($this->pdo);
        Bootstrap::seedDemo($this->pdo);

        $shopsBefore = (int) $this->pdo->query("SELECT COUNT(*) FROM shops WHERE shop_id = 'shop_1'")->fetchColumn();
        $productsBefore = (int) $this->pdo->query("SELECT COUNT(*) FROM products WHERE shop_id = 'shop_1'")->fetchColumn();
        $this->assertSame(1, $shopsBefore);
        $this->assertGreaterThan(0, $productsBefore);

        Bootstrap::resetDemoData($this->pdo);

        $shopsAfter = (int) $this->pdo->query("SELECT COUNT(*) FROM shops WHERE shop_id = 'shop_1'")->fetchColumn();
        $productsAfter = (int) $this->pdo->query("SELECT COUNT(*) FROM products WHERE shop_id = 'shop_1'")->fetchColumn();
        $this->assertSame(1, $shopsAfter);
        $this->assertSame(0, $productsAfter);
    }

    public function testCursorHelperPaginatesRows(): void
    {
        $rows = [
            ['id' => 'a1', 'name' => 'One'],
            ['id' => 'a2', 'name' => 'Two'],
            ['id' => 'a3', 'name' => 'Three'],
        ];
        $page = Http::cursor($rows, 2, 'id');
        $this->assertCount(2, $page['items']);
        $this->assertTrue($page['has_more']);
        $this->assertSame(base64_encode('a2'), $page['next_cursor']);
    }
}
