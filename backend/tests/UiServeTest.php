<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The repo-root front controller must serve the built SPA for browser URLs
 * while keeping /v1/* and /api/* on api.php. See root .htaccess.
 */
final class UiServeTest extends TestCase
{
    /**
     * @return array{status: int, body: string}
     */
    private static function get(string $path): array
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $body = @file_get_contents('http://127.0.0.1' . $path, false, $ctx);
        self::assertNotFalse($body, "GET {$path} did not respond");

        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $status, 'body' => (string) $body];
    }

    public function testRootServesSpaIndexHtml(): void
    {
        $res = self::get('/');
        $this->assertSame(200, $res['status'], 'Bare / must serve the built SPA, not 403/404');
        $this->assertStringContainsString('<div id="root">', $res['body']);
        $this->assertStringContainsString('Krushi Kendra', $res['body']);
    }

    public function testApiRoutesStillReachFrontController(): void
    {
        $res = self::get('/v1/auth/login');
        $this->assertGreaterThanOrEqual(400, $res['status'], 'API route must still hit api.php, not the SPA');
        $decoded = json_decode($res['body'], true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('error', $decoded);
    }
}
