<?php

declare(strict_types=1);

namespace KrushiKendra\Central;

/**
 * Runtime configuration for Company Central ERP (zero external dependencies).
 */
final readonly class Config
{
    public function __construct(
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPass,
        public string $appSecret,
        public bool $demoMode,
    ) {
    }

    /**
     * @param array<string, mixed> $env
     */
    public static function fromEnv(array $env): self
    {
        $get = static function (string $key, string $default = '') use ($env): string {
            if (array_key_exists($key, $env) && $env[$key] !== '' && $env[$key] !== null) {
                return (string) $env[$key];
            }
            $val = getenv($key);
            return ($val !== false && $val !== '') ? (string) $val : $default;
        };

        $demoRaw = strtolower($get('DEMO_MODE', 'false'));
        $demoMode = in_array($demoRaw, ['1', 'true', 'yes', 'on'], true);

        return new self(
            dbHost: $get('DB_HOST', '127.0.0.1'),
            dbPort: (int) $get('DB_PORT', '3306'),
            dbName: $get('DB_NAME', 'krushi_central'),
            dbUser: $get('DB_USER', 'kk_user'),
            dbPass: $get('DB_PASS', ''),
            appSecret: $get('APP_SECRET', 'dev-central-secret-2026'),
            demoMode: $demoMode,
        );
    }
}
