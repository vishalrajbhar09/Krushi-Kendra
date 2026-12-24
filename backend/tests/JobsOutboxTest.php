<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Jobs;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class JobsOutboxTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private ShopContext $ctx;
    /** @var array<string, mixed> */
    private array $overLimitOfflineBill;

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
        $this->pdo = (new Database($this->config))->pdo();
        Bootstrap::migrate($this->pdo);
        Bootstrap::resetDemoData($this->pdo);

        $this->pdo->exec(
            "INSERT INTO shops (shop_id, name, owner_name, gstin)
             VALUES ('shop_1', 'Krushi Kendra', 'Kavya', '27AABCK1234F1Z5')
             ON DUPLICATE KEY UPDATE name = VALUES(name)"
        );
        $this->pdo->exec(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role)
             VALUES ('u_owner_1', 'shop_1', 'owner', '" . Auth::hashPassword('secret') . "', 'Kavya', 'owner')"
        );
        $this->pdo->exec(
            "INSERT INTO products (shop_id, product_id, name, brand, category, sku, barcode, gst_rate, mrp, sale_price)
             VALUES ('shop_1', 'p_1', 'Urea 45 kg', 'Krushi Urea', 'Fertilizers', 'UREA45', '8901000000011', 0.05, 270.00, 265.00)"
        );
        $this->pdo->exec(
            "INSERT INTO batches (shop_id, batch_id, product_id, batch_no, expiry_date, qty_on_hand, mrp, purchase_rate)
             VALUES ('shop_1', 'b_1', 'p_1', 'B-204', '" . date('Y-m-d', strtotime('+90 days')) . "', 20, 270.00, 235.00)"
        );
        $this->pdo->exec(
            "INSERT INTO farmers (shop_id, farmer_id, name, mobile, credit_limit, udhaar_balance, credit_hold)
             VALUES ('shop_1', 'f_1', 'Rameshwar', '9876543210', 1000.00, 900.00, 0)"
        );

        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
        $this->overLimitOfflineBill = [
            'client_bill_id' => 'offline-over-1',
            'counter_id' => 'c1',
            'farmer_id' => 'f_1',
            'offline_created_at' => '2026-12-23T10:15:00+05:30',
            'payment' => ['mode' => 'udhaar', 'splits' => [['mode' => 'udhaar', 'amount' => 556.5]]],
            'items' => [['product_id' => 'p_1', 'batch_id' => 'b_1', 'qty' => 2, 'rate' => 265, 'gst_rate' => 0.05]],
        ];
    }

    private function scalar(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    public function testOfflineReplayCreditHoldSurfacesAlert(): void
    {
        try {
            Jobs::replayOfflineBill($this->pdo, $this->ctx, $this->overLimitOfflineBill, 'k_off_1');
            $this->fail('Expected AppException credit_hold');
        } catch (AppException $e) {
            $this->assertSame('credit_hold', $e->code);
            $this->assertSame(409, $e->status);
        }
        $this->assertSame(
            1,
            (int) $this->scalar("SELECT COUNT(*) FROM outbox_events WHERE event_type = 'billing.conflict'")
        );
    }

    public function testLazyDrainDedupLeaseBackoffDlqAndThrottle(): void
    {
        $past = date('Y-m-d H:i:s', time() - 60);
        Jobs::enqueue($this->pdo, $this->ctx, 'test.job', 'dedup-abc', $past, ['n' => 1]);
        Jobs::enqueue($this->pdo, $this->ctx, 'test.job', 'dedup-abc', $past, ['n' => 2]);

        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM jobs WHERE dedup_key = 'dedup-abc'"));

        $alwaysFail = static function (): void {
            throw new RuntimeException('Transient failure');
        };

        // Attempt 1 -> status='failed', attempts=1
        $this->assertSame(1, Jobs::drain($this->pdo, $this->ctx, $alwaysFail, force: true));
        $row1 = $this->pdo->query("SELECT status, attempts FROM jobs WHERE dedup_key = 'dedup-abc'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('failed', $row1['status']);
        $this->assertSame(1, (int) $row1['attempts']);

        // Throttled when force=false right after drain (<60s)
        $this->pdo->exec("UPDATE jobs SET scheduled_for = DATE_SUB(NOW(), INTERVAL 10 SECOND) WHERE dedup_key = 'dedup-abc'");
        $this->assertSame(0, Jobs::drain($this->pdo, $this->ctx, $alwaysFail, force: false));

        // Attempt 2 -> status='failed', attempts=2
        $this->assertSame(1, Jobs::drain($this->pdo, $this->ctx, $alwaysFail, force: true));
        $this->pdo->exec("UPDATE jobs SET scheduled_for = DATE_SUB(NOW(), INTERVAL 10 SECOND) WHERE dedup_key = 'dedup-abc'");

        // Attempt 3 -> status='dlq', attempts=3
        $this->assertSame(1, Jobs::drain($this->pdo, $this->ctx, $alwaysFail, force: true));
        $row3 = $this->pdo->query("SELECT status, attempts FROM jobs WHERE dedup_key = 'dedup-abc'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('dlq', $row3['status']);
        $this->assertSame(3, (int) $row3['attempts']);
    }

    public function testAuthenticatedRequestTriggersThrottledDrain(): void
    {
        $past = date('Y-m-d H:i:s', time() - 60);
        Jobs::enqueue($this->pdo, $this->ctx, 'noop', 'auto-drain-1', $past, ['ok' => true]);

        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $res = Router::handleForTest('GET', '/v1/outbox', $this->pdo, $this->config, [], ['Authorization' => "Bearer {$token}"]);
        $this->assertSame(200, $res['status']);
        $this->assertSame('done', $this->scalar("SELECT status FROM jobs WHERE dedup_key = 'auto-drain-1'"));
    }
}
