<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Backup;
use KrushiKendra\Domain\Billing;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class BackupTest extends TestCase
{
    private PDO $pdo;
    private ShopContext $ctx;

    protected function setUp(): void
    {
        $config = Config::fromEnv($_ENV + $_SERVER + [
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => getenv('DB_NAME') ?: 'krushi_kendra',
            'DB_USER' => getenv('DB_USER') ?: 'kk_user',
            'DB_PASS' => getenv('DB_PASS') ?: 'kk_pass',
            'APP_SECRET' => getenv('APP_SECRET') ?: 'dev-secret-krushi-kendra-2026',
            'DEMO_MODE' => 'true',
        ]);
        $this->pdo = (new Database($config))->pdo();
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
        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
    }

    public function testBackupExportRestoreRoundtrip(): void
    {
        Billing::create($this->pdo, $this->ctx, [
            'client_bill_id' => 'bak-1',
            'counter_id' => 'c1',
            'payment' => ['mode' => 'cash', 'splits' => [['mode' => 'cash', 'amount' => 556.5]]],
            'items' => [['product_id' => 'p_1', 'batch_id' => 'b_1', 'qty' => 2, 'rate' => 265, 'gst_rate' => 0.05]],
        ], 'bak-k1');

        $beforeBills = (int) $this->pdo->query("SELECT COUNT(*) FROM bills")->fetchColumn();
        $this->assertSame(1, $beforeBills);

        $chunks = [];
        Backup::exportEncrypted($this->pdo, 'StrongPass123', static function (string $chunk) use (&$chunks): void {
            $chunks[] = $chunk;
        });
        $encrypted = implode('', $chunks);
        $this->assertNotEmpty($encrypted);
        $this->assertStringNotContainsString('Krushi Kendra', $encrypted);

        // Wrong passphrase must fail GCM tag verification
        $wrongFailed = false;
        try {
            Backup::decrypt($encrypted, 'WrongPassphrase');
        } catch (AppException $e) {
            $wrongFailed = ($e->code === 'invalid_backup_passphrase');
        }
        $this->assertTrue($wrongFailed);

        $plainSql = Backup::decrypt($encrypted, 'StrongPass123');
        $this->assertStringContainsString('INSERT INTO', $plainSql);

        // Wipe tables and restore
        Bootstrap::resetDemoData($this->pdo);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM bills")->fetchColumn());

        Backup::restore($this->pdo, $plainSql);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM bills")->fetchColumn());
        $this->assertSame(18, (int) $this->pdo->query("SELECT qty_on_hand FROM batches WHERE batch_id = 'b_1'")->fetchColumn());
    }
}
