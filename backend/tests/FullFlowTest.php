<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\Backup;
use KrushiKendra\Router;
use PDO;
use PHPUnit\Framework\TestCase;

final class FullFlowTest extends TestCase
{
    private PDO $pdo;
    private Config $config;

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
        Bootstrap::seedDemo($this->pdo);
    }

    public function testFullShopDayFlow(): void
    {
        // 1. Login
        $login = Router::handleForTest('POST', '/v1/auth/login', $this->pdo, $this->config, [
            'username' => 'owner',
            'password' => 'secret',
        ]);
        $this->assertSame(200, $login['status']);
        $headers = ['Authorization' => 'Bearer ' . $login['body']['token']];

        // 2. CSV Import
        $future = date('Y-m-d', strtotime('+200 days'));
        $csv = "name,category,sku,barcode,gst_rate,batch_no,expiry_date,qty,mrp,purchase_rate\n"
            . "Potash 50kg,Fertilizers,MOP50,8901000000888,0.05,B-MOP,{$future},20,1700,1450\n";
        $imp = Router::handleForTest('POST', '/v1/stock/import-csv', $this->pdo, $this->config, ['csv' => $csv], $headers);
        $this->assertSame(200, $imp['status']);
        $this->assertSame(1, $imp['body']['inserted']);

        // 3. Split bill (Cash + Udhaar) for Sita Devi (f_2, limit 5000, balance 2400)
        $prodRes = Router::handleForTest('GET', '/v1/products?q=MOP50', $this->pdo, $this->config, [], $headers);
        $prodId = $prodRes['body']['items'][0]['product_id'];
        // 2 * 1700 * 1.05 = 3570 -> 2000 cash + 1570 udhaar
        $bill = Router::handleForTest('POST', '/v1/bills', $this->pdo, $this->config, [
            'client_bill_id' => 'e2e-full-day-1',
            'farmer_id' => 'f_2',
            'payment' => [
                'mode' => 'split',
                'splits' => [
                    ['mode' => 'cash', 'amount' => 2000],
                    ['mode' => 'udhaar', 'amount' => 1570],
                ],
            ],
            'items' => [['product_id' => $prodId, 'qty' => 2, 'rate' => 1700, 'gst_rate' => 0.05]],
        ], $headers + ['Idempotency-Key' => 'full-day-bill-1']);
        $this->assertSame(200, $bill['status']);
        $this->assertEquals(3570.0, $bill['body']['total']);

        // 4. Repayment
        $repay = Router::handleForTest('POST', '/v1/udhaar/f_2/repayment', $this->pdo, $this->config, [
            'amount' => 1000,
            'mode' => 'upi',
        ], $headers);
        $this->assertSame(200, $repay['status']);
        $this->assertEquals(2970.0, $repay['body']['udhaar_balance']);

        // 5. PO -> GRN
        $po = Router::handleForTest('POST', '/v1/purchase-orders', $this->pdo, $this->config, [
            'supplier_id' => 'sup_depot',
            'status' => 'submitted',
            'lines' => [['product_id' => $prodId, 'ordered_qty' => 10, 'unit_price' => 1450]],
        ], $headers);
        $this->assertSame(201, $po['status']);

        $grn = Router::handleForTest('POST', '/v1/grn', $this->pdo, $this->config, [
            'po_id' => $po['body']['po_id'],
            'lines' => [[
                'product_id' => $prodId,
                'batch_no' => 'B-MOP-2',
                'expiry_date' => $future,
                'received_qty' => 10,
                'unit_cost' => 1450,
            ]],
        ], $headers + ['Idempotency-Key' => 'full-day-grn-1']);
        $this->assertSame(200, $grn['status']);

        // 6. Financial report
        $rep = Router::handleForTest(
            'GET',
            '/v1/reports',
            $this->pdo,
            $this->config,
            [],
            $headers,
            ['from' => date('Y-m-01'), 'to' => date('Y-m-d')]
        );
        $this->assertSame(200, $rep['status']);
        $this->assertEquals(3570.0, $rep['body']['net_sales']);

        // 7. Encrypted backup export -> reset -> restore roundtrip
        $export = Router::handleForTest('GET', '/v1/backup/export', $this->pdo, $this->config, [], $headers + [
            'X-Backup-Passphrase' => 'ShopOwnerKey99',
        ]);
        $this->assertSame(200, $export['status']);
        $plainSql = Backup::decrypt($export['raw'], 'ShopOwnerKey99');

        Bootstrap::resetDemoData($this->pdo);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM bills")->fetchColumn());

        Backup::restore($this->pdo, $plainSql);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM bills")->fetchColumn());

        // 8. Re-running Bootstrap::migrate on populated DB stays idempotent
        Bootstrap::migrate($this->pdo);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM bills")->fetchColumn());
    }

    public function testFutureSyncHooksReturnDocumented501(): void
    {
        $reg = Router::handleForTest('POST', '/api/auth/register-shop', $this->pdo, $this->config, [
            'shop_name' => 'Test Shop',
        ]);
        $this->assertSame(501, $reg['status']);
        $this->assertSame('not_implemented', $reg['body']['error']['code']);
        $this->assertArrayHasKey('contract', $reg['body']);

        $sync = Router::handleForTest('POST', '/api/sync/handshake', $this->pdo, $this->config, [
            'shop_id' => 'shop_1',
        ]);
        $this->assertSame(501, $sync['status']);
        $this->assertSame('not_implemented', $sync['body']['error']['code']);
        $this->assertArrayHasKey('contract', $sync['body']);

        // Verify live Apache rewrite for /api/sync/handshake
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => '{}',
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $raw = @file_get_contents('http://127.0.0.1/api/sync/handshake', false, $ctx);
        $decoded = json_decode((string) $raw, true);
        $this->assertSame('not_implemented', $decoded['error']['code'] ?? null);
    }
}
