<?php

declare(strict_types=1);

namespace KrushiKendra;

use PDO;

/**
 * Password hashing and stateless HMAC-SHA256 signed session tokens.
 */
final class Auth
{
    private const int TOKEN_TTL_SECONDS = 86400;

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function issueToken(
        string $shopId,
        string $userId,
        string $role = 'owner',
        ?string $secret = null,
    ): string {
        $signingSecret = $secret ?? Config::fromEnv($_ENV + $_SERVER)->appSecret;
        $now = time();
        $payload = [
            'shop_id' => $shopId,
            'user_id' => $userId,
            'role' => $role,
            'iat' => $now,
            'exp' => $now + self::TOKEN_TTL_SECONDS,
        ];

        $encodedPayload = self::b64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $sig = self::b64UrlEncode(hash_hmac('sha256', $encodedPayload, $signingSecret, true));

        return $encodedPayload . '.' . $sig;
    }

    public static function authenticate(PDO $pdo, string $bearer, ?Config $config = null): ShopContext
    {
        $token = trim($bearer);
        if (preg_match('/^\s*Bearer\s+(.+)\s*$/i', $token, $m) === 1) {
            $token = trim($m[1]);
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new AppException('unauthenticated', 'Invalid session token', 401);
        }

        [$encodedPayload, $encodedSig] = $parts;
        $secret = ($config ?? Config::fromEnv($_ENV + $_SERVER))->appSecret;
        $expectedSig = self::b64UrlEncode(hash_hmac('sha256', $encodedPayload, $secret, true));

        if (!hash_equals($expectedSig, $encodedSig)) {
            throw new AppException('unauthenticated', 'Invalid session signature', 401);
        }

        $rawJson = self::b64UrlDecode($encodedPayload);
        $claims = json_decode($rawJson, true);
        if (!is_array($claims)) {
            throw new AppException('unauthenticated', 'Malformed session payload', 401);
        }

        $shopId = (string) ($claims['shop_id'] ?? '');
        $userId = (string) ($claims['user_id'] ?? '');
        $exp = (int) ($claims['exp'] ?? 0);

        if ($shopId === '' || $userId === '' || $exp < time()) {
            throw new AppException('unauthenticated', 'Session expired or incomplete', 401);
        }

        if (($claims['role'] ?? '') === 'farmer') {
            $fStmt = $pdo->prepare(
                'SELECT farmer_id, shop_id FROM farmers WHERE farmer_id = ? AND shop_id = ? LIMIT 1'
            );
            $fStmt->execute([$userId, $shopId]);
            $farmer = $fStmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($farmer)) {
                throw new AppException('unauthenticated', 'Farmer session no longer valid', 401);
            }

            return new ShopContext(
                shopId: (string) $farmer['shop_id'],
                userId: (string) $farmer['farmer_id'],
                role: 'farmer',
            );
        }

        $stmt = $pdo->prepare(
            'SELECT user_id, shop_id, role FROM users WHERE user_id = ? AND shop_id = ? LIMIT 1'
        );
        $stmt->execute([$userId, $shopId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($user)) {
            throw new AppException('unauthenticated', 'User session no longer valid', 401);
        }

        return new ShopContext(
            shopId: (string) $user['shop_id'],
            userId: (string) $user['user_id'],
            role: (string) $user['role'],
        );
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
