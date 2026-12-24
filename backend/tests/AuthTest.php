<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class AuthTest extends TestCase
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
     * @param array<string, string> $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    private function request(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        ?Config $configOverride = null,
    ): array {
        return Router::handleForTest(
            $method,
            $path,
            $this->pdo,
            $configOverride ?? $this->config,
            $body,
            $headers,
        );
    }

    public function testLoginAndTenantScoping(): void
    {
        $r = $this->request('POST', '/v1/auth/login', ['username' => 'owner', 'password' => 'wrong']);
        $this->assertSame(401, $r['status']);
        $this->assertSame('invalid_credentials', $r['body']['error']['code']);
        $this->assertNotEmpty($r['body']['error']['request_id']);

        $r = $this->request('POST', '/v1/auth/login', ['username' => 'owner', 'password' => 'secret']);
        $this->assertSame(200, $r['status']);
        $this->assertSame('shop_1', $r['body']['shop_id']);
        $this->assertNotEmpty($r['body']['token']);

        $this->assertSame(
            401,
            $this->request('GET', '/v1/auth/me', [], ['Authorization' => 'Bearer bad'])['status']
        );

        $me = $this->request('GET', '/v1/auth/me', [], ['Authorization' => 'Bearer ' . $r['body']['token']]);
        $this->assertSame(200, $me['status']);
        $this->assertSame('shop_1', $me['body']['shop_id']);
        $this->assertSame('owner', $me['body']['username']);
    }

    public function testShopIdInRequestBodyIsIgnoredAndTamperedTokenRejected(): void
    {
        $login = $this->request('POST', '/v1/auth/login', [
            'username' => 'owner',
            'password' => 'secret',
            'shop_id' => 'shop_evil',
        ]);
        $this->assertSame(200, $login['status']);
        $this->assertSame('shop_1', $login['body']['shop_id']);

        $token = $login['body']['token'];
        $parts = explode('.', $token);
        $this->assertCount(2, $parts);

        // Tamper payload shop_id while keeping original signature
        $payload = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
        $payload['shop_id'] = 'shop_evil';
        $tampered = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=') . '.' . $parts[1];

        $this->expectException(AppException::class);
        Auth::authenticate($this->pdo, $tampered, $this->config);
    }

    public function testDemoResetIsGuardedByDemoMode(): void
    {
        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);

        $prodConfig = new Config(
            $this->config->dbHost,
            $this->config->dbPort,
            $this->config->dbName,
            $this->config->dbUser,
            $this->config->dbPass,
            $this->config->appSecret,
            false,
        );

        $denied = $this->request('POST', '/v1/auth/demo-reset', [], ['Authorization' => "Bearer {$token}"], $prodConfig);
        $this->assertSame(403, $denied['status']);
        $this->assertSame('demo_disabled', $denied['body']['error']['code']);

        $ok = $this->request('POST', '/v1/auth/demo-reset', [], ['Authorization' => "Bearer {$token}"]);
        $this->assertSame(200, $ok['status']);
        $this->assertTrue($ok['body']['ok']);
    }

    public function testApacheFrontControllerRewriteAndErrorEnvelope(): void
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => json_encode(['username' => 'owner', 'password' => 'secret']),
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $raw = @file_get_contents('http://127.0.0.1/v1/auth/login', false, $ctx);
        $this->assertNotFalse($raw, 'Apache front controller at http://127.0.0.1/v1/auth/login did not respond');
        $data = json_decode($raw, true);
        $this->assertIsArray($data);
        $this->assertSame('shop_1', $data['shop_id'] ?? null);
        $this->assertNotEmpty($data['token'] ?? null);

        $meCtx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "Authorization: Bearer {$data['token']}\r\n",
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $meRaw = @file_get_contents('http://127.0.0.1/v1/auth/me', false, $meCtx);
        $meData = json_decode((string) $meRaw, true);
        $this->assertSame('shop_1', $meData['shop_id'] ?? null);

        // Unauthenticated error envelope check over HTTP
        $badCtx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $badRaw = @file_get_contents('http://127.0.0.1/v1/auth/me', false, $badCtx);
        $badData = json_decode((string) $badRaw, true);
        $this->assertSame('unauthenticated', $badData['error']['code'] ?? null);
        $this->assertArrayHasKey('request_id', $badData['error'] ?? []);
        $this->assertArrayHasKey('retryable', $badData['error'] ?? []);
    }
}
