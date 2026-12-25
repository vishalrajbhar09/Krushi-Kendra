<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class FarmerAuthTest extends TestCase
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

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function login(array $body): array
    {
        return Router::handleForTest('POST', '/v1/farmer/auth/login', $this->pdo, $this->config, $body);
    }

    public function testFarmerTokenAuthenticatesAgainstFarmersTable(): void
    {
        $res = $this->login(['mobile' => '9811122334', 'pin' => '1234', 'pin_confirm' => '1234']);
        $this->assertSame(200, $res['status']);
        $token = $res['body']['token'];
        $this->assertSame('farmer', $res['body']['role']);

        $ctx = ShopContext::fromRequest($this->pdo, $this->config, ['authorization' => 'Bearer ' . $token]);
        $this->assertSame('farmer', $ctx->role);
        $this->assertSame('f_2', $ctx->userId);
    }

    public function testFirstLoginPinValidation(): void
    {
        $bad = $this->login(['mobile' => '9822244556', 'pin' => 'abc', 'pin_confirm' => 'abc']);
        $this->assertSame(422, $bad['status']);
        $this->assertSame('invalid_pin', $bad['body']['error']['code']);

        $mismatch = $this->login(['mobile' => '9822244556', 'pin' => '1234', 'pin_confirm' => '9999']);
        $this->assertSame(422, $mismatch['status']);
        $this->assertSame('invalid_pin', $mismatch['body']['error']['code']);

        $stmt = $this->pdo->prepare("SELECT pin_hash FROM farmers WHERE farmer_id = 'f_3'");
        $stmt->execute();
        $this->assertNull($stmt->fetchColumn());

        $noConfirm = $this->login(['mobile' => '9822244556', 'pin' => '1234']);
        $this->assertSame(422, $noConfirm['status']);
        $this->assertSame('invalid_pin', $noConfirm['body']['error']['code']);
    }

    public function testFirstLoginSetsPinAndIssuesToken(): void
    {
        $res = $this->login(['mobile' => '9822244556', 'pin' => '5678', 'pin_confirm' => '5678']);
        $this->assertSame(200, $res['status']);
        $this->assertSame('farmer', $res['body']['role']);

        $again = $this->login(['mobile' => '9822244556', 'pin' => '5678']);
        $this->assertSame(200, $again['status']);
    }

    public function testUnknownMobileMatchesWrongPinResponse(): void
    {
        $unknown = $this->login(['mobile' => '0000000000', 'pin' => '1234']);
        $wrong = $this->login(['mobile' => '9811122334', 'pin' => '0000']);
        $this->assertSame(401, $unknown['status']);
        $this->assertSame(401, $wrong['status']);
        $this->assertSame($unknown['body']['error']['code'], $wrong['body']['error']['code']);
        $this->assertSame($unknown['body']['error']['message'], $wrong['body']['error']['message']);
    }

    public function testRateLimitAfterFiveFailures(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login(['mobile' => '9811122334', 'pin' => '9999']);
        }
        $blocked = $this->login(['mobile' => '9811122334', 'pin' => '9999']);
        $this->assertSame(429, $blocked['status']);
        $this->assertTrue($blocked['body']['error']['retryable'] === true);

        $correct = $this->login(['mobile' => '9811122334', 'pin' => '1234']);
        $this->assertSame(429, $correct['status']);
    }

    public function testSuccessfulLoginClearsAttempts(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login(['mobile' => '9811122334', 'pin' => '9999']);
        }
        $ok = $this->login(['mobile' => '9811122334', 'pin' => '1234']);
        $this->assertSame(200, $ok['status']);

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE mobile = '9811122334'");
        $stmt->execute();
        $this->assertSame(0, (int) $stmt->fetchColumn());

        for ($i = 0; $i < 4; $i++) {
            $this->login(['mobile' => '9811122334', 'pin' => '9999']);
        }
        $this->assertSame(200, $this->login(['mobile' => '9811122334', 'pin' => '1234'])['status']);
    }
}
