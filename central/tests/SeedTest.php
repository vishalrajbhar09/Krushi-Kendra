<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Tests;

use KrushiKendra\Central\Bootstrap;
use KrushiKendra\Central\Config;
use KrushiKendra\Central\Database;
use KrushiKendra\Central\Domain\Dashboards;
use KrushiKendra\Central\Router;
use PDO;
use PHPUnit\Framework\TestCase;

final class SeedTest extends TestCase
{
    private PDO $pdo;
    private Config $config;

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
        $this->pdo->exec('DELETE FROM schemes');
        $this->pdo->exec('DELETE FROM company_products');
        $this->pdo->exec('DELETE FROM brands');
        $this->pdo->exec('DELETE FROM distributors');
    }

    public function testSeedDemoIsDeterministicIdempotentAndPopulatesThreeFakeShopsViaIngest(): void
    {
        Bootstrap::seedDemo($this->pdo);
        $firstOv = Dashboards::overview($this->pdo);
        $firstTrend = Dashboards::salesTrend($this->pdo, date('Y-m-d', strtotime('-30 days')), date('Y-m-d'));

        $this->assertSame(3, $firstOv['active_shops']); // shop_1 is pending; shop_f1..f3 active
        $this->assertGreaterThan(0.0, $firstOv['net_sales']);
        $this->assertGreaterThan(0, $firstOv['bills_count']);

        // Running seedDemo a second time must not double numbers
        Bootstrap::seedDemo($this->pdo);
        $secondOv = Dashboards::overview($this->pdo);
        $this->assertEquals($firstOv, $secondOv);

        // Fresh reset produces exact same deterministic figures
        $this->pdo->exec('DELETE FROM sync_events');
        $this->pdo->exec('DELETE FROM shop_daily_sales');
        $this->pdo->exec('DELETE FROM shops');
        $this->pdo->exec('DELETE FROM admin_users');
        Bootstrap::seedDemo($this->pdo);
        $thirdOv = Dashboards::overview($this->pdo);
        $thirdTrend = Dashboards::salesTrend($this->pdo, date('Y-m-d', strtotime('-30 days')), date('Y-m-d'));
        $this->assertEquals($firstOv, $thirdOv);
        $this->assertEquals($firstTrend, $thirdTrend);
    }

    public function testDemoResetEndpointRequiresDemoModeAndResetsCleanly(): void
    {
        Bootstrap::seedDemo($this->pdo);
        $login = Router::handleForTest('POST', '/v1/auth/login', $this->pdo, $this->config, [
            'username' => 'admin',
            'password' => 'secret',
        ]);
        $headers = ['authorization' => 'Bearer ' . $login['body']['token']];

        // Disabled when DEMO_MODE=false
        $prodCfg = Config::fromEnv([
            'DB_HOST' => $this->config->dbHost,
            'DB_PORT' => (string) $this->config->dbPort,
            'DB_NAME' => $this->config->dbName,
            'DB_USER' => $this->config->dbUser,
            'DB_PASS' => $this->config->dbPass,
            'APP_SECRET' => $this->config->appSecret,
            'DEMO_MODE' => 'false',
        ]);
        $denied = Router::handleForTest('POST', '/v1/auth/demo-reset', $this->pdo, $prodCfg, [], $headers);
        $this->assertSame(403, $denied['status']);
        $this->assertSame('demo_disabled', $denied['body']['error']['code']);

        // Allowed in DEMO_MODE=true
        $reset = Router::handleForTest('POST', '/v1/auth/demo-reset', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $reset['status']);
        $this->assertSame('ok', $reset['body']['status']);
        $this->assertSame(3, Dashboards::overview($this->pdo)['active_shops']);
    }

    public function testSeedDemoProducesAtLeastTwoShopAndTwoFarmerSchemes(): void
    {
        Bootstrap::seedDemo($this->pdo);

        $shopSchemes = (int) $this->pdo->query("SELECT COUNT(*) FROM schemes WHERE audience = 'shop'")->fetchColumn();
        $farmerSchemes = (int) $this->pdo->query("SELECT COUNT(*) FROM schemes WHERE audience = 'farmer'")->fetchColumn();

        $this->assertGreaterThanOrEqual(2, $shopSchemes);
        $this->assertGreaterThanOrEqual(2, $farmerSchemes);
    }
}
