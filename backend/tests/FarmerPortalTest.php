<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Router;
use PDO;
use PHPUnit\Framework\TestCase;

final class FarmerPortalTest extends TestCase
{
    private PDO $pdo;
    private Config $config;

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
        $db = new Database($this->config);
        $this->pdo = $db->pdo();
        Bootstrap::migrate($this->pdo);
        Bootstrap::resetDemoData($this->pdo);
        Bootstrap::seedDemo($this->pdo);
    }

    public function testMigrateAddsFarmerPinColumnsIdempotently(): void
    {
        $cols = $this->pdo->query("SHOW COLUMNS FROM farmers LIKE 'pin_hash'")->fetchAll();
        $this->assertNotEmpty($cols);
        $cols = $this->pdo->query("SHOW COLUMNS FROM farmers LIKE 'pin_set_at'")->fetchAll();
        $this->assertNotEmpty($cols);

        Bootstrap::migrate($this->pdo);
        Bootstrap::migrate($this->pdo);
        $this->assertTrue(true);
    }

    public function testMigrateCreatesLoginAttemptsAndSchemesTables(): void
    {
        foreach (['login_attempts', 'schemes'] as $table) {
            $stmt = $this->pdo->prepare(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute([$table]);
            $this->assertNotEmpty($stmt->fetchAll(), "missing table {$table}");
        }
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function asFarmer(string $method, string $path): array
    {
        $login = Router::handleForTest('POST', '/v1/farmer/auth/login', $this->pdo, $this->config, [
            'mobile' => '9811122334',
            'pin' => '1234',
        ]);
        $query = [];
        $qStr = (string) parse_url($path, PHP_URL_QUERY);
        if ($qStr !== '') {
            parse_str($qStr, $query);
        }
        return Router::handleForTest(
            $method,
            $path,
            $this->pdo,
            $this->config,
            [],
            ['authorization' => 'Bearer ' . $login['body']['token']],
            array_map('strval', $query)
        );
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function asStaff(string $method, string $path): array
    {
        $login = Router::handleForTest('POST', '/v1/auth/login', $this->pdo, $this->config, [
            'username' => 'owner',
            'password' => 'secret',
        ]);
        return Router::handleForTest(
            $method,
            $path,
            $this->pdo,
            $this->config,
            [],
            ['authorization' => 'Bearer ' . $login['body']['token']]
        );
    }

    public function testFarmerForbiddenFromRetailerRoutes(): void
    {
        foreach (['/v1/products', '/v1/dashboard', '/v1/farmers', '/v1/reports'] as $path) {
            $res = $this->asFarmer('GET', $path);
            $this->assertSame(403, $res['status'], $path);
            $this->assertSame('forbidden', $res['body']['error']['code']);
        }
    }

    public function testStaffForbiddenFromFarmerRoutes(): void
    {
        foreach (['/v1/farmer/me', '/v1/farmer/dashboard', '/v1/farmer/bills', '/v1/farmer/schemes'] as $path) {
            $res = $this->asStaff('GET', $path);
            $this->assertSame(403, $res['status'], $path);
            $this->assertSame('forbidden', $res['body']['error']['code']);
        }
    }

    public function testBillsScopedToSessionFarmer(): void
    {
        $this->pdo->exec(
            "INSERT IGNORE INTO bills (bill_id, shop_id, bill_no, farmer_id, status, total, udhaar_amount)
             VALUES ('b_t_f1', 'shop_1', 'TEST-F1', 'f_1', 'active', 300.00, 100.00),
                    ('b_t_f2', 'shop_1', 'TEST-F2', 'f_2', 'active', 500.00, 200.00)"
        );

        $res = $this->asFarmer('GET', '/v1/farmer/bills');
        $this->assertSame(200, $res['status']);
        $this->assertNotEmpty($res['body']['items']);
        foreach ($res['body']['items'] as $bill) {
            $stmt = $this->pdo->prepare('SELECT farmer_id FROM bills WHERE bill_id = ?');
            $stmt->execute([$bill['bill_id']]);
            $this->assertSame('f_2', $stmt->fetchColumn());
        }

        $tampered = $this->asFarmer('GET', '/v1/farmer/bills?farmer_id=f_1&limit=100');
        $this->assertSame(200, $tampered['status']);
        foreach ($tampered['body']['items'] as $bill) {
            $stmt = $this->pdo->prepare('SELECT farmer_id FROM bills WHERE bill_id = ?');
            $stmt->execute([$bill['bill_id']]);
            $this->assertSame('f_2', $stmt->fetchColumn());
        }
    }

    public function testDashboardMatchesSessionFarmer(): void
    {
        $this->pdo->exec(
            "INSERT IGNORE INTO bills (bill_id, shop_id, bill_no, farmer_id, status, total, udhaar_amount)
             VALUES ('b_d1', 'shop_1', 'D-1', 'f_2', 'active', 100.00, 50.00),
                    ('b_d2', 'shop_1', 'D-2', 'f_2', 'active', 200.00, 100.00),
                    ('b_d3', 'shop_1', 'D-3', 'f_2', 'active', 300.00, 150.00),
                    ('b_d4', 'shop_1', 'D-4', 'f_2', 'active', 400.00, 200.00)"
        );

        $res = $this->asFarmer('GET', '/v1/farmer/dashboard');
        $this->assertSame(200, $res['status']);
        $stmt = $this->pdo->prepare("SELECT udhaar_balance, credit_limit, credit_hold FROM farmers WHERE farmer_id = 'f_2'");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame((float) $row['udhaar_balance'], (float) $res['body']['farmer']['udhaar_balance']);
        $this->assertSame((float) $row['credit_limit'], (float) $res['body']['farmer']['credit_limit']);
        $this->assertSame((bool) $row['credit_hold'], (bool) $res['body']['farmer']['credit_hold']);
        $this->assertLessThanOrEqual(3, count($res['body']['recent_bills']));
    }

    public function testMeReturnsProfileAndShop(): void
    {
        $res = $this->asFarmer('GET', '/v1/farmer/me');
        $this->assertSame(200, $res['status']);
        $this->assertSame('Sita Devi', $res['body']['farmer']['name']);
        $this->assertNotEmpty($res['body']['shop']['name']);
    }

    public function testSchemesExcludeExpired(): void
    {
        $this->pdo->exec("INSERT IGNORE INTO schemes VALUES ('sch_t_active','Active Farmer Offer','brand','b1','discount',10,DATE_SUB(CURDATE(), INTERVAL 1 DAY),DATE_ADD(CURDATE(), INTERVAL 10 DAY),1,'farmer')");
        $this->pdo->exec("INSERT IGNORE INTO schemes VALUES ('sch_t_expired','Expired','brand','b1','discount',10,DATE_SUB(CURDATE(), INTERVAL 30 DAY),DATE_SUB(CURDATE(), INTERVAL 1 DAY),1,'farmer')");
        $this->pdo->exec("INSERT IGNORE INTO schemes VALUES ('sch_t_shop','Shop Only','brand','b1','discount',10,DATE_SUB(CURDATE(), INTERVAL 1 DAY),DATE_ADD(CURDATE(), INTERVAL 10 DAY),1,'shop')");

        $res = $this->asFarmer('GET', '/v1/farmer/schemes');
        $this->assertSame(200, $res['status']);
        $ids = array_column($res['body']['items'], 'scheme_id');
        $this->assertContains('sch_t_active', $ids);
        $this->assertNotContains('sch_t_expired', $ids);
        $this->assertNotContains('sch_t_shop', $ids);
    }

    public function testSeedCreatesActiveFarmerSchemes(): void
    {
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM schemes WHERE audience = 'farmer' AND starts_on <= CURDATE() AND ends_on >= CURDATE()");
        $this->assertGreaterThanOrEqual(2, (int) $stmt->fetchColumn());
        $shop = $this->pdo->query("SELECT COUNT(*) FROM schemes WHERE audience = 'shop'")->fetchColumn();
        $this->assertGreaterThanOrEqual(1, (int) $shop);

        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM schemes')->fetchColumn();
        Bootstrap::seedDemo($this->pdo);
        $after = (int) $this->pdo->query('SELECT COUNT(*) FROM schemes')->fetchColumn();
        $this->assertSame($before, $after);
    }
}
