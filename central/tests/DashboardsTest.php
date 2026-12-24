<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Tests;

use KrushiKendra\Central\Bootstrap;
use KrushiKendra\Central\Config;
use KrushiKendra\Central\Database;
use KrushiKendra\Central\Domain\Dashboards;
use KrushiKendra\Central\Domain\Ingest;
use KrushiKendra\Central\Domain\Registry;
use KrushiKendra\Central\Router;
use PDO;
use PHPUnit\Framework\TestCase;

final class DashboardsTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private string $shopToken;

    protected function setUp(): void
    {
        $this->config = Config::fromEnv($_ENV + $_SERVER + [
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => getenv('DB_NAME') ?: 'krushi_central',
            'DB_USER' => getenv('DB_USER') ?: 'kk_user',
            'DB_PASS' => getenv('DB_PASS') ?: 'kk_pass',
            'APP_SECRET' => getenv('APP_SECRET') ?: 'dev-central-secret-2026',
            'DEMO_MODE' => 'true',
        ]);
        $this->pdo = (new Database($this->config))->pdo();
        Bootstrap::migrate($this->pdo);
        $this->pdo->exec('DELETE FROM sync_events');
        $this->pdo->exec('DELETE FROM shop_daily_sales');
        $this->pdo->exec('DELETE FROM shops');
        $this->pdo->exec('DELETE FROM admin_users');
        Bootstrap::seedCore($this->pdo);

        $reg = Registry::registerShop($this->pdo, [
            'shop_name' => 'Krushi Kendra Agro Services',
            'gstin' => '27AABCK1234F1Z5',
            'owner_phone' => '9876543210',
        ]);
        $this->shopToken = $reg['central_token'];
    }

    public function testZeroDivisionGuardAndEmptyOverview(): void
    {
        $overview = Dashboards::overview($this->pdo);
        $this->assertEquals(0.0, $overview['net_sales']);
        $this->assertSame(0, $overview['bills_count']);
        $this->assertEquals(0.0, $overview['udhaar_outstanding']);
        $this->assertSame(1, $overview['active_shops']);
        $this->assertSame(0, $overview['conflicts_open']);

        $this->assertSame([], Dashboards::categoryShare($this->pdo, '2026-12-01', '2026-12-31'));
        $this->assertSame([], Dashboards::brandShare($this->pdo, '2026-12-01', '2026-12-31'));
    }

    public function testOverviewTrendLeagueShareHealthAndConflictsThroughRoutes(): void
    {
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));

        Ingest::handshake($this->pdo, 'shop_1', 0, [
            [
                'event_id' => 1,
                'event_type' => 'bill.created',
                'created_at' => $yesterday . 'T10:00:00Z',
                'payload_json' => json_encode([
                    'bill_id' => 'b1',
                    'client_bill_id' => 'cb_1',
                    'billed_at' => $yesterday . 'T10:00:00Z',
                    'total' => 1000.0,
                    'gst_total' => 50.0,
                    'payment' => ['cash' => 400.0, 'upi' => 0.0, 'card' => 0.0, 'udhaar' => 600.0],
                    'credit_snapshot' => ['credit_limit' => 5000.0, 'udhaar_balance' => 600.0],
                    'lines' => [
                        ['product_name' => 'Urea', 'category' => 'Fertilizers', 'brand' => 'Krushi', 'qty' => 2, 'amount' => 1000.0],
                    ],
                ]),
            ],
            [
                'event_id' => 2,
                'event_type' => 'udhaar.repayment',
                'created_at' => $today . 'T09:00:00Z',
                'payload_json' => json_encode([
                    'farmer_id' => 'f_1',
                    'amount' => 250.0,
                    'mode' => 'cash',
                    'paid_at' => $today . 'T09:00:00Z',
                ]),
            ],
            [
                'event_id' => 3,
                'event_type' => 'bill.created',
                'created_at' => $today . 'T11:00:00Z',
                'payload_json' => json_encode([
                    'bill_id' => 'b2',
                    'client_bill_id' => 'cb_1', // duplicate client_bill_id conflict
                    'billed_at' => $today . 'T11:00:00Z',
                    'total' => 500.0,
                    'gst_total' => 25.0,
                    'payment' => ['cash' => 500.0, 'upi' => 0.0, 'card' => 0.0, 'udhaar' => 0.0],
                    'credit_snapshot' => ['credit_limit' => 5000.0, 'udhaar_balance' => 350.0],
                    'lines' => [
                        ['product_name' => 'Seeds', 'category' => 'Seeds', 'brand' => 'Mahyco', 'qty' => 1, 'amount' => 500.0],
                    ],
                ]),
            ],
        ]);

        // Unauthenticated dashboard call must fail 401
        $unauth = Router::handleForTest('GET', '/v1/dashboard/overview', $this->pdo, $this->config);
        $this->assertSame(401, $unauth['status']);

        // Admin login
        $login = Router::handleForTest('POST', '/v1/auth/login', $this->pdo, $this->config, [
            'username' => 'admin',
            'password' => 'secret',
        ]);
        $this->assertSame(200, $login['status']);
        $authHeaders = ['authorization' => 'Bearer ' . $login['body']['token']];

        $ov = Router::handleForTest('GET', '/v1/dashboard/overview', $this->pdo, $this->config, [], $authHeaders);
        $this->assertSame(200, $ov['status']);
        $this->assertEquals(1500.0, $ov['body']['net_sales']);
        $this->assertSame(2, $ov['body']['bills_count']);
        $this->assertEquals(350.0, $ov['body']['udhaar_outstanding']); // 600 - 250
        $this->assertSame(1, $ov['body']['active_shops']);
        $this->assertSame(1, $ov['body']['conflicts_open']);

        $trend = Router::handleForTest('GET', '/v1/dashboard/sales-trend', $this->pdo, $this->config, [], $authHeaders, ['from' => $yesterday, 'to' => $today]);
        $this->assertSame(200, $trend['status']);
        $this->assertCount(2, $trend['body']['items']);
        $this->assertEquals(1000.0, $trend['body']['items'][0]['gross']);
        $this->assertEquals(500.0, $trend['body']['items'][1]['gross']);

        $cat = Router::handleForTest('GET', '/v1/dashboard/category-share', $this->pdo, $this->config, [], $authHeaders, ['from' => $yesterday, 'to' => $today]);
        $this->assertSame(200, $cat['status']);
        $this->assertCount(2, $cat['body']['items']);
        $this->assertSame('Fertilizers', $cat['body']['items'][0]['label']);
        $this->assertEquals(66.7, $cat['body']['items'][0]['pct']);

        $brand = Router::handleForTest('GET', '/v1/dashboard/brand-share', $this->pdo, $this->config, [], $authHeaders, ['from' => $yesterday, 'to' => $today]);
        $this->assertSame(200, $brand['status']);
        $this->assertCount(2, $brand['body']['items']);

        $league = Router::handleForTest('GET', '/v1/dashboard/shop-league', $this->pdo, $this->config, [], $authHeaders);
        $this->assertSame(200, $league['status']);
        $this->assertCount(1, $league['body']['items']);
        $this->assertSame('shop_1', $league['body']['items'][0]['shop_id']);
        $this->assertEquals(1500.0, $league['body']['items'][0]['net_sales']);

        $health = Router::handleForTest('GET', '/v1/sync-health', $this->pdo, $this->config, [], $authHeaders);
        $this->assertSame(200, $health['status']);
        $this->assertSame(3, $health['body']['items'][0]['events_ingested']);
        $this->assertSame(1, $health['body']['items'][0]['conflicts']);

        $conflicts = Router::handleForTest('GET', '/v1/conflicts', $this->pdo, $this->config, [], $authHeaders);
        $this->assertSame(200, $conflicts['status']);
        $this->assertCount(1, $conflicts['body']['items']);
        $this->assertSame('duplicate_client_bill_id', $conflicts['body']['items'][0]['conflict_reason']);
    }
}
