<?php

declare(strict_types=1);

namespace KrushiKendra\Tests;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Bootstrap;
use KrushiKendra\Config;
use KrushiKendra\Database;
use KrushiKendra\Domain\MiniStore;
use KrushiKendra\Router;
use KrushiKendra\ShopContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class MiniStoreTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private ShopContext $ctx;
    private ShopContext $otherCtx;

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
            "INSERT INTO shops (shop_id, name, owner_name, gstin) VALUES
             ('shop_1', 'Krushi Kendra', 'Kavya', '27AABCK1234F1Z5'),
             ('shop_2', 'Other Shop', 'Other', '27OTHER1234F1Z5')
             ON DUPLICATE KEY UPDATE name = VALUES(name)"
        );
        $this->pdo->exec(
            "INSERT IGNORE INTO users (user_id, shop_id, username, password_hash, full_name, role) VALUES
             ('u_owner_1', 'shop_1', 'owner', '" . Auth::hashPassword('secret') . "', 'Kavya', 'owner'),
             ('u_owner_2', 'shop_2', 'owner2', '" . Auth::hashPassword('secret') . "', 'Other', 'owner')"
        );

        $this->ctx = new ShopContext('shop_1', 'u_owner_1', 'owner');
        $this->otherCtx = new ShopContext('shop_2', 'u_owner_2', 'owner');
    }

    public function testSequentialAdvanceOnlyAndRejectsSkipReverseCompletedAndCrossTenant(): void
    {
        $order = MiniStore::createOrder($this->pdo, $this->ctx, [
            'farmer_name' => 'Sita Devi',
            'farmer_mobile' => '9811122334',
            'items' => [['product_id' => 'p_1', 'name' => 'Urea 45 kg', 'qty' => 2, 'price' => 265]],
        ]);
        $orderId = $order['order_id'];
        $this->assertSame(1, $order['step']);

        // 1 -> 7 skip rejected with 422 invalid_step
        try {
            MiniStore::advanceStep($this->pdo, $this->ctx, $orderId, ['step' => 7]);
            $this->fail('Expected AppException invalid_step for 1->7');
        } catch (AppException $e) {
            $this->assertSame('invalid_step', $e->code);
            $this->assertSame(422, $e->status);
        }

        // 1 -> 2 valid
        $step2 = MiniStore::advanceStep($this->pdo, $this->ctx, $orderId);
        $this->assertSame(2, $step2['step']);
        $this->assertSame('Review', $step2['step_label']);

        // Advance sequentially 2 -> 3 -> 4 -> 5 -> 6 -> 7
        for ($expected = 3; $expected <= 7; $expected++) {
            $res = MiniStore::advanceStep($this->pdo, $this->ctx, $orderId, ['step' => $expected]);
            $this->assertSame($expected, $res['step']);
        }

        // 7 -> 1 reverse rejected with 422 order_completed (or invalid_step, both 422)
        try {
            MiniStore::advanceStep($this->pdo, $this->ctx, $orderId, ['step' => 1]);
            $this->fail('Expected AppException when reversing completed order');
        } catch (AppException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('order_completed', $e->code);
        }

        // Advancing a completed order with no body rejected with 422 order_completed
        try {
            MiniStore::advanceStep($this->pdo, $this->ctx, $orderId);
            $this->fail('Expected AppException order_completed');
        } catch (AppException $e) {
            $this->assertSame('order_completed', $e->code);
            $this->assertSame(422, $e->status);
        }

        // Reverse check on non-completed step (e.g. step 3 -> 2) -> 422 invalid_step
        $order2 = MiniStore::createOrder($this->pdo, $this->ctx, [
            'farmer_name' => 'Mahesh',
            'items' => [['product_id' => 'p_1', 'qty' => 1, 'price' => 265]],
        ]);
        MiniStore::advanceStep($this->pdo, $this->ctx, $order2['order_id']); // 1->2
        MiniStore::advanceStep($this->pdo, $this->ctx, $order2['order_id']); // 2->3
        try {
            MiniStore::advanceStep($this->pdo, $this->ctx, $order2['order_id'], ['step' => 2]);
            $this->fail('Expected AppException invalid_step for 3->2');
        } catch (AppException $e) {
            $this->assertSame('invalid_step', $e->code);
            $this->assertSame(422, $e->status);
        }

        // Tenant isolation: other shop gets 404 order_not_found
        try {
            MiniStore::advanceStep($this->pdo, $this->otherCtx, $orderId);
            $this->fail('Expected AppException order_not_found for cross-tenant access');
        } catch (AppException $e) {
            $this->assertSame('order_not_found', $e->code);
            $this->assertSame(404, $e->status);
        }
    }

    public function testMiniStoreHttpEndpoints(): void
    {
        $token = Auth::issueToken('shop_1', 'u_owner_1', 'owner', $this->config->appSecret);
        $headers = ['Authorization' => "Bearer {$token}"];

        $created = Router::handleForTest('POST', '/v1/mini-store/orders', $this->pdo, $this->config, [
            'farmer_name' => 'Rameshwar',
            'items' => [['product_id' => 'p_1', 'qty' => 2, 'price' => 265]],
        ], $headers);
        $this->assertSame(201, $created['status']);
        $orderId = $created['body']['order_id'];

        $list = Router::handleForTest('GET', '/v1/mini-store/orders', $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $list['status']);
        $this->assertCount(1, $list['body']['items']);

        $skip = Router::handleForTest('PATCH', "/v1/mini-store/orders/{$orderId}", $this->pdo, $this->config, ['step' => 7], $headers);
        $this->assertSame(422, $skip['status']);
        $this->assertSame('invalid_step', $skip['body']['error']['code']);

        $ok = Router::handleForTest('PATCH', "/v1/mini-store/orders/{$orderId}", $this->pdo, $this->config, [], $headers);
        $this->assertSame(200, $ok['status']);
        $this->assertSame(2, $ok['body']['step']);
    }
}
