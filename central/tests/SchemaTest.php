<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Tests;

use KrushiKendra\Central\Bootstrap;
use KrushiKendra\Central\Config;
use KrushiKendra\Central\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SchemaTest extends TestCase
{
    private Database $db;
    private PDO $pdo;

    protected function setUp(): void
    {
        $config = Config::fromEnv($_ENV + $_SERVER + [
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => getenv('DB_NAME') ?: 'krushi_central',
            'DB_USER' => getenv('DB_USER') ?: 'kk_user',
            'DB_PASS' => getenv('DB_PASS') ?: 'kk_pass',
            'APP_SECRET' => getenv('APP_SECRET') ?: 'dev-central-secret-2026',
            'DEMO_MODE' => getenv('DEMO_MODE') ?: 'true',
        ]);
        $this->db = new Database($config);
        $this->pdo = $this->db->pdo();
    }

    public function testSchemaIsIdempotentAndInnoDBWithShopKey(): void
    {
        Bootstrap::migrate($this->pdo);
        Bootstrap::migrate($this->pdo);

        $expectedTables = [
            'admin_users',
            'shops',
            'sync_events',
            'shop_daily_sales',
            'company_products',
            'brands',
            'schemes',
            'distributors',
        ];

        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($expectedTables as $t) {
            $this->assertContains($t, $tables, "Missing central table {$t}");
        }

        $engineStmt = $this->pdo->query(
            "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sync_events'"
        );
        $this->assertSame('InnoDB', $engineStmt->fetchColumn());

        $syncIdx = $this->pdo->query(
            "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sync_events' AND NON_UNIQUE = 0
             GROUP BY INDEX_NAME"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('shop_id,event_id', $syncIdx);

        $rollupIdx = $this->pdo->query(
            "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_daily_sales' AND NON_UNIQUE = 0
             GROUP BY INDEX_NAME"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('shop_id,day,category,brand', $rollupIdx);

        // Verify transaction rollback on exception
        try {
            $this->db->transaction(function (PDO $tx): void {
                $tx->exec("INSERT INTO brands (brand_id, name, is_company_brand) VALUES ('br_rb', 'RollbackBrand', 1)");
                throw new RuntimeException('Rollback check');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('Rollback check', $e->getMessage());
        }
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM brands WHERE brand_id = 'br_rb'")->fetchColumn()
        );
    }

    public function testHealthEndpointOverApache(): void
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $raw = @file_get_contents('http://127.0.0.1/health', false, $ctx);
        $this->assertNotFalse($raw, 'Central Apache front controller at http://127.0.0.1/health did not respond');
        $data = json_decode($raw, true);
        $this->assertSame(['status' => 'ok'], $data);
    }
}
