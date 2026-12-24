<?php

declare(strict_types=1);

namespace KrushiKendra;

/**
 * Runtime configuration loaded from environment variables (zero external deps).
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
        $dotEnv = self::readDotEnv(__DIR__ . '/../../.env');
        $get = static function (string $key, string $default = '') use ($env, $dotEnv): string {
            if (array_key_exists($key, $env) && $env[$key] !== '' && $env[$key] !== null) {
                return (string) $env[$key];
            }
            $val = getenv($key);
            if ($val !== false && $val !== '') {
                return (string) $val;
            }
            if (array_key_exists($key, $dotEnv) && $dotEnv[$key] !== '') {
                return $dotEnv[$key];
            }
            return $default;
        };

        $demoRaw = strtolower($get('DEMO_MODE', 'false'));
        $demoMode = in_array($demoRaw, ['1', 'true', 'yes', 'on'], true);

        return new self(
            dbHost: $get('DB_HOST', '127.0.0.1'),
            dbPort: (int) $get('DB_PORT', '3306'),
            dbName: $get('DB_NAME', 'krushi_kendra'),
            dbUser: $get('DB_USER', 'kk_user'),
            dbPass: $get('DB_PASS', ''),
            appSecret: $get('APP_SECRET', 'change-me-in-production'),
            demoMode: $demoMode,
        );
    }

    /**
     * @return array<string, string>
     */
    private static function readDotEnv(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $out = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $trimmed, 2);
            $out[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
        }
        return $out;
    }
}
