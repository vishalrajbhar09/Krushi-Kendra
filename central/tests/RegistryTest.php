<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Tests;

use KrushiKendra\Central\AppException;
use KrushiKendra\Central\Auth;
use KrushiKendra\Central\Bootstrap;
use KrushiKendra\Central\Config;
use KrushiKendra\Central\Database;
use KrushiKendra\Central\Domain\Registry;
use KrushiKendra\Central\Router;
use PDO;
use PHPUnit\Framework\TestCase;

final class RegistryTest extends TestCase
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
        Bootstrap::seedCore($this->pdo);
    }

    public function testRegisterActivatesPendingShopByGstin(): void
    {
        $res = Registry::registerShop($this->pdo, [
            'shop_name' => 'Krushi Kendra Agro Services',
            'gstin' => '27AABCK1234F1Z5',
            'owner_phone' => '9876543210',
        ]);

        $this->assertSame(['shop_id', 'central_token'], array_keys($res));
        $this->assertSame('shop_1', $res['shop_id']);
        $this->assertSame(32, strlen($res['central_token']));

        $row = $this->pdo->query("SELECT status, central_token_hash, owner_phone FROM shops WHERE shop_id = 'shop_1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('active', $row['status']);
        $this->assertSame(Auth::hashToken($res['central_token']), $row['central_token_hash']);
        $this->assertSame('9876543210', $row['owner_phone']);

        Auth::verifyShopToken($this->pdo, 'shop_1', $res['central_token']);
    }

    public function testRegisterUnknownGstinRejected(): void
    {
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM shops')->fetchColumn();
        try {
            Registry::registerShop($this->pdo, [
                'shop_name' => 'Unknown Shop',
                'gstin' => '99UNKNOWN9999Z1',
                'owner_phone' => '9999999999',
            ]);
            $this->fail('Expected AppException shop_not_found');
        } catch (AppException $e) {
            $this->assertSame('shop_not_found', $e->code);
            $this->assertSame(422, $e->status);
        }
        $after = (int) $this->pdo->query('SELECT COUNT(*) FROM shops')->fetchColumn();
        $this->assertSame($before, $after);
    }

    public function testRegisterIsIdempotentPerGstin(): void
    {
        $r1 = Registry::registerShop($this->pdo, [
            'shop_name' => 'Krushi Kendra Agro Services',
            'gstin' => '27AABCK1234F1Z5',
            'owner_phone' => '9876500001',
        ]);
        $r2 = Registry::registerShop($this->pdo, [
            'shop_name' => 'Krushi Kendra Agro Services',
            'gstin' => '27AABCK1234F1Z5',
            'owner_phone' => '9876500002',
        ]);

        $this->assertSame($r1['shop_id'], $r2['shop_id']);
        $this->assertNotSame($r1['central_token'], $r2['central_token']);
        Auth::verifyShopToken($this->pdo, 'shop_1', $r2['central_token']);
    }

    public function testAdminLoginMeAndBadTokenRejection(): void
    {
        $badLogin = Router::handleForTest('POST', '/v1/auth/login', $this->pdo, $this->config, [
            'username' => 'admin',
            'password' => 'wrong',
        ]);
        $this->assertSame(401, $badLogin['status']);

        $okLogin = Router::handleForTest('POST', '/v1/auth/login', $this->pdo, $this->config, [
            'username' => 'admin',
            'password' => 'secret',
        ]);
        $this->assertSame(200, $okLogin['status']);
        $this->assertNotEmpty($okLogin['body']['token']);
        $this->assertSame('admin', $okLogin['body']['admin']['username']);

        $me = Router::handleForTest(
            'GET',
            '/v1/auth/me',
            $this->pdo,
            $this->config,
            [],
            ['Authorization' => 'Bearer ' . $okLogin['body']['token']]
        );
        $this->assertSame(200, $me['status']);
        $this->assertSame('admin_1', $me['body']['admin_id']);

        $regHttp = Router::handleForTest('POST', '/api/auth/register-shop', $this->pdo, $this->config, [
            'shop_name' => 'Krushi Kendra Agro Services',
            'gstin' => '27AABCK1234F1Z5',
            'owner_phone' => '9876543210',
        ]);
        $this->assertSame(200, $regHttp['status']);
        $this->assertSame('shop_1', $regHttp['body']['shop_id']);

        $this->expectException(AppException::class);
        Auth::verifyShopToken($this->pdo, 'shop_1', 'invalid-shop-token');
    }
}
