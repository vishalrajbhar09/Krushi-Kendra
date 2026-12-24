<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Api;

use KrushiKendra\Central\AppException;
use KrushiKendra\Central\Auth;
use KrushiKendra\Central\Bootstrap;
use KrushiKendra\Central\Config;
use KrushiKendra\Central\Domain\Registry;
use PDO;

/**
 * Central admin authentication and shop registration endpoints.
 */
final class AuthController
{
    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function registerShop(PDO $pdo, array $body): array
    {
        return Registry::registerShop($pdo, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function login(PDO $pdo, Config $cfg, array $body): array
    {
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($username === '' || $password === '') {
            throw new AppException('invalid_credentials', 'Username and password are required', 401);
        }

        $stmt = $pdo->prepare(
            'SELECT admin_id, username, password_hash, full_name, role FROM admin_users WHERE username = ? LIMIT 1'
        );
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || !Auth::verifyPassword($password, (string) $row['password_hash'])) {
            throw new AppException('invalid_credentials', 'Invalid username or password', 401);
        }

        $token = Auth::issueAdminToken((string) $row['admin_id'], (string) $row['role'], $cfg->appSecret);

        return [
            'token' => $token,
            'admin' => [
                'admin_id' => (string) $row['admin_id'],
                'username' => (string) $row['username'],
                'full_name' => (string) $row['full_name'],
                'role' => (string) $row['role'],
            ],
        ];
    }

    /**
     * @param array{admin_id: string, role: string} $admin
     * @return array<string, mixed>
     */
    public static function me(PDO $pdo, array $admin): array
    {
        $stmt = $pdo->prepare(
            'SELECT admin_id, username, full_name, role FROM admin_users WHERE admin_id = ? LIMIT 1'
        );
        $stmt->execute([$admin['admin_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new AppException('unauthenticated', 'Admin account not found', 401);
        }

        return [
            'admin_id' => (string) $row['admin_id'],
            'username' => (string) $row['username'],
            'full_name' => (string) $row['full_name'],
            'role' => (string) $row['role'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function demoReset(PDO $pdo, Config $cfg): array
    {
        if (!$cfg->demoMode) {
            throw new AppException('demo_disabled', 'Demo reset is disabled when DEMO_MODE is false.', 403);
        }
        Bootstrap::demoReset($pdo);
        return ['status' => 'ok'];
    }
}
