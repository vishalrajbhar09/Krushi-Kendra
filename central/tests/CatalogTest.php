<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Tests;

use KrushiKendra\Central\Bootstrap;
use KrushiKendra\Central\Config;
use KrushiKendra\Central\Database;
use KrushiKendra\Central\Router;
use PDO;
use PHPUnit\Framework\TestCase;

final class CatalogTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private string $adminToken;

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
        $this->pdo->exec('DELETE FROM schemes');
        $this->pdo->exec('DELETE FROM company_products');
        $this->pdo->exec('DELETE FROM brands');
        $this->pdo->exec('DELETE FROM distributors');
        $this->pdo->exec('DELETE FROM admin_users');
        $this->pdo->exec('DELETE FROM shops');
        Bootstrap::seedCore($this->pdo);

        $login = Router::handleForTest('POST', '/v1/auth/login', $this->pdo, $this->config, [
            'username' => 'admin',
            'password' => 'secret',
        ]);
        $this->adminToken = $login['body']['token'];
    }

    public function testCatalogIncludesCompanyAndCompetitorWithActiveSchemeHighlight(): void
    {
        $headers = ['authorization' => 'Bearer ' . $this->adminToken];

        $res = Router::handleForTest('GET', '/v1/catalog/products', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $res['status']);
        $items = $res['body']['items'];
        $this->assertGreaterThanOrEqual(6, count($items));

        $companyCount = count(array_filter($items, static fn (array $i): bool => $i['is_company_brand'] === true));
        $competitorCount = count(array_filter($items, static fn (array $i): bool => $i['is_company_brand'] === false));
        $highlightedCount = count(array_filter($items, static fn (array $i): bool => $i['highlighted'] === true));
        $this->assertGreaterThanOrEqual(4, $companyCount);
        $this->assertGreaterThanOrEqual(2, $competitorCount); // never filtered out
        $this->assertGreaterThanOrEqual(1, $highlightedCount);

        $schemes = Router::handleForTest('GET', '/v1/catalog/schemes', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $schemes['status']);
        $this->assertGreaterThanOrEqual(2, count($schemes['body']['items']));
    }

    public function testDistributorsSupportRegionAndBrandFilters(): void
    {
        $headers = ['authorization' => 'Bearer ' . $this->adminToken];

        $all = Router::handleForTest('GET', '/v1/distributors', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $all['status']);
        $this->assertCount(3, $all['body']['items']);

        $byRegion = Router::handleForTest('GET', '/v1/distributors', $this->pdo, $this->config, [], $headers, ['region' => 'Western India']);
        $this->assertSame(200, $byRegion['status']);
        $this->assertCount(1, $byRegion['body']['items']);
        $this->assertSame('company_depot', $byRegion['body']['items'][0]['type']);

        $byBrand = Router::handleForTest('GET', '/v1/distributors', $this->pdo, $this->config, [], $headers, ['brand_id' => 'brand_comp']);
        $this->assertSame(200, $byBrand['status']);
        $this->assertCount(2, $byBrand['body']['items']);
    }

    public function testOrderPoolingIs501StubWithContract(): void
    {
        $headers = ['authorization' => 'Bearer ' . $this->adminToken];

        $res = Router::handleForTest('POST', '/api/orders/pool', $this->pdo, $this->config, ['items' => []], $headers);
        $this->assertSame(501, $res['status']);
        $this->assertSame('not_implemented', $res['body']['error']['code']);
        $this->assertArrayHasKey('contract', $res['body']);
        $this->assertSame('/api/orders/pool', $res['body']['contract']['endpoint']);
    }

    public function testSchemesFilterByAudience(): void
    {
        $headers = ['authorization' => 'Bearer ' . $this->adminToken];

        $all = Router::handleForTest('GET', '/v1/catalog/schemes', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $all['status']);
        $allAudiences = array_column($all['body']['items'], 'audience');
        $this->assertContains('shop', $allAudiences);
        $this->assertContains('farmer', $allAudiences);

        $shopOnly = Router::handleForTest('GET', '/v1/catalog/schemes', $this->pdo, $this->config, [], $headers, ['audience' => 'shop']);
        $this->assertSame(200, $shopOnly['status']);
        $this->assertNotEmpty($shopOnly['body']['items']);
        foreach ($shopOnly['body']['items'] as $row) {
            $this->assertSame('shop', $row['audience']);
        }

        $farmerOnly = Router::handleForTest('GET', '/v1/catalog/schemes', $this->pdo, $this->config, [], $headers, ['audience' => 'farmer']);
        $this->assertSame(200, $farmerOnly['status']);
        $this->assertNotEmpty($farmerOnly['body']['items']);
        foreach ($farmerOnly['body']['items'] as $row) {
            $this->assertSame('farmer', $row['audience']);
        }

        $invalid = Router::handleForTest('GET', '/v1/catalog/schemes', $this->pdo, $this->config, [], $headers, ['audience' => 'banana']);
        $this->assertSame(422, $invalid['status']);
        $this->assertSame('invalid_audience', $invalid['body']['error']['code']);
    }
}
