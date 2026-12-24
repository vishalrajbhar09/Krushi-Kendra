<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Auth and shop-session endpoints (/v1/auth/*).
 */
final class AuthController
{
    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function login(PDO $pdo, Config $config, array $body): array
    {
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($username === '' || $password === '') {
            throw new AppException('invalid_credentials', 'Username and password are required', 401);
        }

        $stmt = $pdo->prepare(
            'SELECT u.user_id, u.shop_id, u.username, u.password_hash, u.full_name, u.role,
                    s.name AS shop_name, s.owner_name, s.gstin, s.licences_json, s.address, s.phone
             FROM users u
             JOIN shops s ON s.shop_id = u.shop_id
             WHERE u.username = ?
             LIMIT 1'
        );
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || !Auth::verify($password, (string) $row['password_hash'])) {
            throw new AppException('invalid_credentials', 'Invalid username or password', 401);
        }

        $token = Auth::issueToken(
            (string) $row['shop_id'],
            (string) $row['user_id'],
            (string) $row['role'],
            $config->appSecret,
        );

        return [
            'token' => $token,
            'shop_id' => (string) $row['shop_id'],
            'user_id' => (string) $row['user_id'],
            'username' => (string) $row['username'],
            'full_name' => (string) $row['full_name'],
            'role' => (string) $row['role'],
            'demo_mode' => $config->demoMode,
            'shop' => [
                'shop_id' => (string) $row['shop_id'],
                'name' => (string) $row['shop_name'],
                'owner_name' => (string) $row['owner_name'],
                'gstin' => (string) $row['gstin'],
                'licences' => json_decode((string) ($row['licences_json'] ?? '{}'), true) ?: [],
                'address' => (string) ($row['address'] ?? ''),
                'phone' => (string) $row['phone'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function logout(): array
    {
        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public static function me(PDO $pdo, ShopContext $ctx, Config $config): array
    {
        $stmt = $pdo->prepare(
            'SELECT u.user_id, u.shop_id, u.username, u.full_name, u.role,
                    s.name AS shop_name, s.owner_name, s.gstin, s.licences_json, s.address, s.phone
             FROM users u
             JOIN shops s ON s.shop_id = u.shop_id
             WHERE u.user_id = ? AND u.shop_id = ?
             LIMIT 1'
        );
        $stmt->execute([$ctx->userId, $ctx->shopId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new AppException('unauthenticated', 'Session user not found', 401);
        }

        return [
            'shop_id' => (string) $row['shop_id'],
            'user_id' => (string) $row['user_id'],
            'username' => (string) $row['username'],
            'full_name' => (string) $row['full_name'],
            'role' => (string) $row['role'],
            'demo_mode' => $config->demoMode,
            'shop' => [
                'shop_id' => (string) $row['shop_id'],
                'name' => (string) $row['shop_name'],
                'owner_name' => (string) $row['owner_name'],
                'gstin' => (string) $row['gstin'],
                'licences' => json_decode((string) ($row['licences_json'] ?? '{}'), true) ?: [],
                'address' => (string) ($row['address'] ?? ''),
                'phone' => (string) $row['phone'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function demoReset(PDO $pdo, ShopContext $ctx, Config $config): array
    {
        if (!$config->demoMode) {
            throw new AppException('demo_disabled', 'Demo reset is disabled when DEMO_MODE is false', 403);
        }

        Bootstrap::resetDemoData($pdo);
        Bootstrap::seedDemo($pdo);

        return [
            'ok' => true,
            'shop_id' => $ctx->shopId,
        ];
    }
}
