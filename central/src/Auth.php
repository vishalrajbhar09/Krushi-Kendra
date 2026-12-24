<?php

declare(strict_types=1);

namespace KrushiKendra\Central;

use PDO;

/**
 * Central admin HMAC session tokens and per-shop central_token hashing/verification.
 */
final class Auth
{
    private const int TOKEN_TTL_SECONDS = 86400;

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function issueAdminToken(
        string $adminId,
        string $role,
        ?string $secret = null,
    ): string {
        $signingSecret = $secret ?? Config::fromEnv($_ENV + $_SERVER)->appSecret;
        $now = time();
        $payload = [
            'admin_id' => $adminId,
            'role' => $role,
            'iat' => $now,
            'exp' => $now + self::TOKEN_TTL_SECONDS,
        ];

        $encodedPayload = self::b64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $sig = self::b64UrlEncode(hash_hmac('sha256', $encodedPayload, $signingSecret, true));

        return $encodedPayload . '.' . $sig;
    }

    /**
     * @return array{admin_id: string, role: string}
     */
    public static function verifyAdminToken(PDO $pdo, string $token, ?Config $config = null): array
    {
        $bearer = self::extractBearer($token);
        $parts = explode('.', $bearer);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new AppException('unauthenticated', 'Authentication required', 401);
        }

        [$encodedPayload, $encodedSig] = $parts;
        $secret = ($config ?? Config::fromEnv($_ENV + $_SERVER))->appSecret;
        $expectedSig = self::b64UrlEncode(hash_hmac('sha256', $encodedPayload, $secret, true));

        if (!hash_equals($expectedSig, $encodedSig)) {
            throw new AppException('unauthenticated', 'Invalid admin session signature', 401);
        }

        $claims = json_decode(self::b64UrlDecode($encodedPayload), true);
        if (!is_array($claims)) {
            throw new AppException('unauthenticated', 'Malformed session token', 401);
        }

        $adminId = (string) ($claims['admin_id'] ?? '');
        $exp = (int) ($claims['exp'] ?? 0);
        if ($adminId === '' || $exp < time()) {
            throw new AppException('unauthenticated', 'Session expired', 401);
        }

        $stmt = $pdo->prepare('SELECT admin_id, role FROM admin_users WHERE admin_id = ? LIMIT 1');
        $stmt->execute([$adminId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new AppException('unauthenticated', 'Admin account not found', 401);
        }

        return [
            'admin_id' => (string) $row['admin_id'],
            'role' => (string) $row['role'],
        ];
    }

    public static function issueShopToken(string $shopId): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function verifyShopToken(PDO $pdo, string $shopId, string $token): void
    {
        $cleanToken = self::extractBearer($token);
        if ($shopId === '' || $cleanToken === '') {
            throw new AppException('invalid_shop_token', 'Shop authentication token required', 401);
        }

        $stmt = $pdo->prepare('SELECT central_token_hash, status FROM shops WHERE shop_id = ? LIMIT 1');
        $stmt->execute([$shopId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new AppException('shop_not_found', "Shop {$shopId} not found", 404);
        }

        $expectedHash = (string) ($row['central_token_hash'] ?? '');
        $providedHash = self::hashToken($cleanToken);

        if ($expectedHash === '' || !hash_equals($expectedHash, $providedHash) || $row['status'] !== 'active') {
            throw new AppException('invalid_shop_token', 'Invalid or inactive shop token', 401);
        }
    }

    /**
     * @param array<string, string> $headers
     */
    public static function bearerFromHeaders(array $headers): string
    {
        $norm = array_change_key_case($headers, CASE_LOWER);
        return self::extractBearer((string) ($norm['authorization'] ?? ''));
    }

    private static function extractBearer(string $raw): string
    {
        $trimmed = trim($raw);
        if (preg_match('/^\s*Bearer\s+(.+)\s*$/i', $trimmed, $m) === 1) {
            return trim($m[1]);
        }
        return $trimmed;
    }

    private static function b64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function b64UrlDecode(string $encoded): string
    {
        $pad = strlen($encoded) % 4;
        if ($pad > 0) {
            $encoded .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
