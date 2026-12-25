<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\AppException;
use KrushiKendra\Auth;
use KrushiKendra\Config;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Farmer portal authentication (/v1/farmer/auth/*).
 */
final class FarmerPortalController
{
    private const int MAX_FAILED_ATTEMPTS = 5;

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function login(PDO $pdo, Config $config, array $body): array
    {
        $mobile = trim((string) ($body['mobile'] ?? ''));
        $pin = (string) ($body['pin'] ?? '');
        $pinConfirm = array_key_exists('pin_confirm', $body) ? (string) $body['pin_confirm'] : null;
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        $attemptStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts
             WHERE mobile = ? AND ip = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
        );
        $attemptStmt->execute([$mobile, $ip]);
        if ((int) $attemptStmt->fetchColumn() >= self::MAX_FAILED_ATTEMPTS) {
            throw new AppException(
                'too_many_attempts',
                'Too many failed login attempts. Please wait 15 minutes and retry.',
                429,
                true,
            );
        }

        if ($mobile === '') {
            self::recordAttempt($pdo, $mobile, $ip);
            throw new AppException('invalid_credentials', 'Invalid mobile number or PIN', 401);
        }

        $stmt = $pdo->prepare(
            'SELECT f.farmer_id, f.shop_id, f.name, f.mobile, f.pin_hash,
                    s.name AS shop_name, s.owner_name, s.gstin, s.licences_json, s.address, s.phone AS shop_phone
             FROM farmers f
             JOIN shops s ON s.shop_id = f.shop_id
             WHERE f.mobile = ?
             ORDER BY f.created_at ASC, f.farmer_id ASC'
        );
        $stmt->execute([$mobile]);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($candidates === []) {
            self::recordAttempt($pdo, $mobile, $ip);
            throw new AppException('invalid_credentials', 'Invalid mobile number or PIN', 401);
        }

        $withPin = array_values(array_filter(
            $candidates,
            static fn (array $row): bool => $row['pin_hash'] !== null && $row['pin_hash'] !== '',
        ));

        if ($withPin !== []) {
            foreach ($withPin as $row) {
                if (Auth::verify($pin, (string) $row['pin_hash'])) {
                    self::clearAttempts($pdo, $mobile, $ip);
                    return self::issueLoginResponse($row, $config);
                }
            }
            self::recordAttempt($pdo, $mobile, $ip);
            throw new AppException('invalid_credentials', 'Invalid mobile number or PIN', 401);
        }

        // First login (pin_hash IS NULL): requires exactly one matching farmer row.
        if (count($candidates) !== 1) {
            self::recordAttempt($pdo, $mobile, $ip);
            throw new AppException('invalid_credentials', 'Invalid mobile number or PIN', 401);
        }

        if (preg_match('/^\d{4,6}$/', $pin) !== 1 || $pinConfirm === null || $pin !== $pinConfirm) {
            throw new AppException('invalid_pin', 'PIN must be 4 to 6 digits and confirmed', 422);
        }

        $row = $candidates[0];
        $pinHash = Auth::hashPassword($pin);
        $pdo->prepare(
            'UPDATE farmers SET pin_hash = ?, pin_set_at = NOW()
             WHERE farmer_id = ? AND shop_id = ? AND pin_hash IS NULL'
        )->execute([$pinHash, $row['farmer_id'], $row['shop_id']]);

        self::clearAttempts($pdo, $mobile, $ip);
        return self::issueLoginResponse($row, $config);
    }

    /**
     * @return array<string, mixed>
     */
    public static function logout(): array
    {
        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public static function me(PDO $pdo, ShopContext $ctx): array
    {
        $row = self::loadFarmerProfile($pdo, $ctx);

        return [
            'farmer' => [
                'farmer_id' => (string) $row['farmer_id'],
                'name' => (string) $row['name'],
                'mobile' => (string) $row['mobile'],
                'village' => (string) $row['village'],
                'crops' => (string) $row['crops'],
                'acreage' => (float) $row['acreage'],
                'preferred_language' => (string) $row['preferred_language'],
                'credit_limit' => (float) $row['credit_limit'],
                'udhaar_balance' => (float) $row['udhaar_balance'],
                'credit_hold' => (int) $row['credit_hold'] === 1,
            ],
            'shop' => [
                'shop_id' => (string) $row['shop_id'],
                'name' => (string) $row['shop_name'],
                'address' => (string) ($row['shop_address'] ?? ''),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function dashboard(PDO $pdo, ShopContext $ctx): array
    {
        $row = self::loadFarmerProfile($pdo, $ctx);

        $billStmt = $pdo->prepare(
            "SELECT bill_id, bill_no, created_at, total, udhaar_amount
             FROM bills
             WHERE shop_id = ? AND farmer_id = ? AND status = 'active'
             ORDER BY created_at DESC, bill_id DESC
             LIMIT 3"
        );
        $billStmt->execute([$ctx->shopId, $ctx->userId]);
        $recentBills = array_map(
            static fn (array $b): array => [
                'bill_id' => (string) $b['bill_id'],
                'bill_no' => (string) $b['bill_no'],
                'created_at' => (string) $b['created_at'],
                'total' => (float) $b['total'],
                'udhaar_amount' => (float) $b['udhaar_amount'],
            ],
            $billStmt->fetchAll(PDO::FETCH_ASSOC)
        );

        return [
            'farmer' => [
                'name' => (string) $row['name'],
                'udhaar_balance' => (float) $row['udhaar_balance'],
                'credit_limit' => (float) $row['credit_limit'],
                'credit_hold' => (int) $row['credit_hold'] === 1,
            ],
            'shop' => [
                'name' => (string) $row['shop_name'],
            ],
            'recent_bills' => $recentBills,
        ];
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function bills(PDO $pdo, ShopContext $ctx, array $query = []): array
    {
        $limit = max(1, min(100, (int) ($query['limit'] ?? 20)));
        $stmt = $pdo->prepare(
            "SELECT bill_id, bill_no, created_at, total, udhaar_amount, status
             FROM bills
             WHERE shop_id = ? AND farmer_id = ? AND status = 'active'
             ORDER BY created_at DESC, bill_id DESC
             LIMIT " . $limit
        );
        $stmt->execute([$ctx->shopId, $ctx->userId]);

        return [
            'items' => array_map(
                static fn (array $b): array => [
                    'bill_id' => (string) $b['bill_id'],
                    'bill_no' => (string) $b['bill_no'],
                    'created_at' => (string) $b['created_at'],
                    'total' => (float) $b['total'],
                    'udhaar_amount' => (float) $b['udhaar_amount'],
                    'status' => (string) $b['status'],
                ],
                $stmt->fetchAll(PDO::FETCH_ASSOC)
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function schemes(PDO $pdo, ShopContext $ctx): array
    {
        // Tenant context checked via Router/ShopContext; schemes table mirrors central offers locally.
        unset($ctx);
        $rows = $pdo->query(
            "SELECT scheme_id, title, scheme_type, value, scope_type, scope_id, starts_on, ends_on, audience
             FROM schemes
             WHERE audience = 'farmer' AND starts_on <= CURDATE() AND ends_on >= CURDATE()
             ORDER BY starts_on DESC, scheme_id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items' => array_map(
                static fn (array $s): array => [
                    'scheme_id' => (string) $s['scheme_id'],
                    'title' => (string) $s['title'],
                    'scheme_type' => (string) $s['scheme_type'],
                    'value' => (float) $s['value'],
                    'scope_type' => (string) $s['scope_type'],
                    'scope_id' => (string) $s['scope_id'],
                    'starts_on' => (string) $s['starts_on'],
                    'ends_on' => (string) $s['ends_on'],
                    'audience' => (string) $s['audience'],
                ],
                $rows
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadFarmerProfile(PDO $pdo, ShopContext $ctx): array
    {
        $stmt = $pdo->prepare(
            'SELECT f.farmer_id, f.shop_id, f.name, f.mobile, f.village, f.crops, f.acreage,
                    f.preferred_language, f.credit_limit, f.udhaar_balance, f.credit_hold,
                    s.name AS shop_name, s.address AS shop_address
             FROM farmers f
             JOIN shops s ON s.shop_id = f.shop_id
             WHERE f.farmer_id = ? AND f.shop_id = ?
             LIMIT 1'
        );
        $stmt->execute([$ctx->userId, $ctx->shopId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new AppException('unauthenticated', 'Farmer profile not found', 401);
        }

        return $row;
    }

    private static function recordAttempt(PDO $pdo, string $mobile, string $ip): void
    {
        $pdo->prepare('INSERT INTO login_attempts (mobile, ip) VALUES (?, ?)')->execute([$mobile, $ip]);
    }

    private static function clearAttempts(PDO $pdo, string $mobile, string $ip): void
    {
        $pdo->prepare('DELETE FROM login_attempts WHERE mobile = ? AND ip = ?')->execute([$mobile, $ip]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function issueLoginResponse(array $row, Config $config): array
    {
        $token = Auth::issueToken(
            (string) $row['shop_id'],
            (string) $row['farmer_id'],
            'farmer',
            $config->appSecret,
        );

        return [
            'token' => $token,
            'shop_id' => (string) $row['shop_id'],
            'user_id' => (string) $row['farmer_id'],
            'username' => (string) $row['mobile'],
            'full_name' => (string) $row['name'],
            'role' => 'farmer',
            'demo_mode' => $config->demoMode,
            'shop' => [
                'shop_id' => (string) $row['shop_id'],
                'name' => (string) $row['shop_name'],
                'owner_name' => (string) $row['owner_name'],
                'gstin' => (string) $row['gstin'],
                'licences' => json_decode((string) ($row['licences_json'] ?? '{}'), true) ?: [],
                'address' => (string) ($row['address'] ?? ''),
                'phone' => (string) $row['shop_phone'],
            ],
        ];
    }
}
