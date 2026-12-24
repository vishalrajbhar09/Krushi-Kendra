<?php

declare(strict_types=1);

namespace KrushiKendra;

use PDO;

/**
 * Authenticated shop and user identity derived strictly from signed session tokens.
 */
final readonly class ShopContext
{
    public function __construct(
        public string $shopId,
        public string $userId,
        public string $role = 'owner',
    ) {
    }

    /**
     * @param array<string, string>|null $headers
     * @param array<string, string>|null $cookies
     */
    public static function fromRequest(
        PDO $pdo,
        ?Config $config = null,
        ?array $headers = null,
        ?array $cookies = null,
    ): self {
        $hdrs = [];
        foreach ($headers ?? Http::requestHeaders() as $k => $v) {
            $hdrs[strtolower((string) $k)] = (string) $v;
        }

        $token = '';
        $authHeader = $hdrs['authorization'] ?? '';
        if (preg_match('/^\s*Bearer\s+(.+)\s*$/i', $authHeader, $m) === 1) {
            $token = $m[1];
        }

        if ($token === '') {
            $cookieMap = $cookies ?? $_COOKIE;
            $token = (string) ($cookieMap['kk_session'] ?? '');
        }

        if ($token === '') {
            throw new AppException('unauthenticated', 'Authentication required', 401);
        }

        return Auth::authenticate($pdo, $token, $config);
    }
}
