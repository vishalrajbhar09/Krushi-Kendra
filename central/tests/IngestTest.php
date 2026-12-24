<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Tests;

use KrushiKendra\Central\AppException;
use KrushiKendra\Central\Bootstrap;
use KrushiKendra\Central\Config;
use KrushiKendra\Central\Database;
use KrushiKendra\Central\Domain\Ingest;
use KrushiKendra\Central\Domain\Registry;
use KrushiKendra\Central\Router;
use PDO;
use PHPUnit\Framework\TestCase;

final class IngestTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private string $shopToken;

    protected function setUp(): void
    {
        $this->config = Config::fromEnv($_ENV + $_SERVER + [
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => getenv('DB_NAME') ?: 'krushi_central',
            'DB_USER' => getenv('DB_USER') ?: 'kk_user',
            'DB_PASS' => getenv('DB_PASS') ?: 'kk_pass',
            'APP_SECRET' => getenv('APP_SECRET') ?: 'dev-central-secret-2026',
            'DEMO_MODE' => 'true',
        ]);
        $this->pdo = (new Database($this->config))->pdo();
        Bootstrap::migrate($this->pdo);
        $this->pdo->exec('DELETE FROM sync_events');
        $this->pdo->exec('DELETE FROM shop_daily_sales');
        $this->pdo->exec('DELETE FROM shops');
        $this->pdo->exec('DELETE FROM admin_users');
        Bootstrap::seedCore($this->pdo);

        $reg = Registry::registerShop($this->pdo, [
            'shop_name' => 'Krushi Kendra Agro Services',
            'gstin' => '27AABCK1234F1Z5',
            'owner_phone' => '9876543210',
        ]);
        $this->shopToken = $reg['central_token'];
    }

    /**
     * @return array<string, mixed>
     */
    private function billEvent(
        int $eventId,
        string $clientBillId,
        float $udhaar = 0.0,
        ?array $creditSnapshot = null,
    ): array {
        $payload = [
            'bill_id' => 'bill_' . $eventId,
            'bill_no' => 'KK-2026-00000' . $eventId,
            'total' => 556.5,
            'gst_total' => 26.5,
            'farmer_id' => $creditSnapshot ? 'f_1' : null,
            'client_bill_id' => $clientBillId,
            'billed_at' => '2026-12-23 11:00:00',
            'payment' => ['cash' => round(556.5 - $udhaar, 2), 'upi' => 0, 'card' => 0, 'udhaar' => $udhaar],
            'credit_snapshot' => $creditSnapshot,
            'lines' => [[
                'product_name' => 'Urea 45 kg',
                'category' => 'Fertilizers',
                'brand' => 'Krushi Urea',
                'qty' => 2,
                'rate' => 265,
                'gst_rate' => 0.05,
                'amount' => 556.5,
            ]],
        ];

        return [
            'event_id' => $eventId,
            'event_type' => 'bill.created',
            'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-23 11:00:00',
        ];
    }

    public function testHandshakeIngestsAndAcksMonotonicCursor(): void
    {
        $res = Ingest::handshake($this->pdo, 'shop_1', 0, [
            $this->billEvent(1, 'cb-1'),
            $this->billEvent(2, 'cb-2'),
        ]);

        $this->assertSame([1, 2], $res['acked_event_ids']);
        $this->assertSame(2, $res['central_cursor']);
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM sync_events WHERE shop_id = 'shop_1'")->fetchColumn());
        $this->assertNotNull($this->pdo->query("SELECT last_sync_at FROM shops WHERE shop_id = 'shop_1'")->fetchColumn());
    }

    public function testResendIsIdempotentAndRollupUnchanged(): void
    {
        $batch = [$this->billEvent(1, 'cb-1'), $this->billEvent(2, 'cb-2')];
        Ingest::handshake($this->pdo, 'shop_1', 0, $batch);
        $second = Ingest::handshake($this->pdo, 'shop_1', 0, $batch);

        $this->assertSame([1, 2], $second['acked_event_ids']);
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM sync_events WHERE shop_id = 'shop_1'")->fetchColumn());
        $gross = (float) $this->pdo->query("SELECT COALESCE(SUM(gross), 0) FROM shop_daily_sales WHERE shop_id = 'shop_1'")->fetchColumn();
        $this->assertEquals(1113.0, $gross);
    }

    public function testBatchOver100Rejected(): void
    {
        $batch = [];
        for ($i = 1; $i <= 101; $i++) {
            $batch[] = $this->billEvent($i, 'cb-' . $i);
        }

        try {
            Ingest::handshake($this->pdo, 'shop_1', 0, $batch);
            $this->fail('Expected AppException batch_too_large');
        } catch (AppException $e) {
            $this->assertSame('batch_too_large', $e->code);
            $this->assertSame(422, $e->status);
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM sync_events')->fetchColumn());
    }

    public function testDuplicateClientBillIdFlaggedNotRejected(): void
    {
        Ingest::handshake($this->pdo, 'shop_1', 0, [$this->billEvent(1, 'dup-bill-1')]);
        $res = Ingest::handshake($this->pdo, 'shop_1', 1, [$this->billEvent(2, 'dup-bill-1')]);

        $this->assertSame([2], $res['acked_event_ids']);
        $row = $this->pdo->query("SELECT conflict_flag, conflict_reason FROM sync_events WHERE shop_id = 'shop_1' AND event_id = 2")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(1, (int) $row['conflict_flag']);
        $this->assertSame('duplicate_client_bill_id', $row['conflict_reason']);
    }

    public function testCreditSnapshotBreachFlagged(): void
    {
        $res = Ingest::handshake($this->pdo, 'shop_1', 0, [
            $this->billEvent(5, 'cb-credit-1', 1200.0, ['credit_limit' => 1000.0, 'udhaar_balance' => 0.0]),
        ]);

        $this->assertSame([5], $res['acked_event_ids']);
        $row = $this->pdo->query("SELECT conflict_flag, conflict_reason FROM sync_events WHERE shop_id = 'shop_1' AND event_id = 5")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(1, (int) $row['conflict_flag']);
        $this->assertSame('credit_limit_breach', $row['conflict_reason']);
    }

    public function testEventAndRollupCommitAtomically(): void
    {
        try {
            Ingest::handshake($this->pdo, 'shop_1', 0, [
                $this->billEvent(1, 'cb-atomic-1'),
                ['event_id' => 'bad', 'event_type' => 'bill.created', 'payload_json' => 'not-json'],
            ]);
            $this->fail('Expected AppException invalid_event');
        } catch (AppException $e) {
            $this->assertSame('invalid_event', $e->code);
            $this->assertSame(422, $e->status);
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM sync_events')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM shop_daily_sales')->fetchColumn());

        // Conflict-flagged event still commits both raw event and rollup
        Ingest::handshake($this->pdo, 'shop_1', 0, [
            $this->billEvent(10, 'cb-breach-roll', 1200.0, ['credit_limit' => 1000.0, 'udhaar_balance' => 0.0]),
        ]);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM sync_events WHERE conflict_flag = 1')->fetchColumn());
        $this->assertEquals(556.5, (float) $this->pdo->query('SELECT COALESCE(SUM(gross), 0) FROM shop_daily_sales')->fetchColumn());
    }

    public function testCorsPreflightAndHandshakeOriginHeaders(): void
    {
        $optCtx = stream_context_create([
            'http' => [
                'method' => 'OPTIONS',
                'header' => "Origin: http://localhost:5173\r\nAccess-Control-Request-Method: POST\r\n",
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        @file_get_contents('http://127.0.0.1/api/sync/handshake', false, $optCtx);
        $optHeaders = implode("\n", $http_response_header ?? []);
        $this->assertStringContainsString('204', $optHeaders);
        $this->assertStringContainsString('Access-Control-Allow-Origin: http://localhost:5173', $optHeaders);

        $postCtx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Origin: http://localhost:5173\r\nContent-Type: application/json\r\nAuthorization: Bearer {$this->shopToken}\r\n",
                'content' => json_encode([
                    'shop_id' => 'shop_1',
                    'last_event_id' => 0,
                    'outbox_batch' => [$this->billEvent(21, 'cb-http-1')],
                ]),
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $raw = @file_get_contents('http://127.0.0.1/api/sync/handshake', false, $postCtx);
        $postHeaders = implode("\n", $http_response_header ?? []);
        $this->assertStringContainsString('Access-Control-Allow-Origin: http://localhost:5173', $postHeaders);
        $decoded = json_decode((string) $raw, true);
        $this->assertSame([21], $decoded['acked_event_ids'] ?? null);
    }

    public function testUnknownShopOrBadTokenRejected(): void
    {
        $badTok = Router::handleForTest('POST', '/api/sync/handshake', $this->pdo, $this->config, [
            'shop_id' => 'shop_1',
            'last_event_id' => 0,
            'outbox_batch' => [],
        ], ['Authorization' => 'Bearer wrong-token']);
        $this->assertSame(401, $badTok['status']);

        try {
            Ingest::handshake($this->pdo, 'shop_unknown', 0, []);
            $this->fail('Expected AppException shop_not_found');
        } catch (AppException $e) {
            $this->assertSame('shop_not_found', $e->code);
            $this->assertSame(404, $e->status);
        }
    }
}
