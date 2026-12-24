<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\AppException;
use KrushiKendra\Database;
use KrushiKendra\Http;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Farmer CRM, Udhaar ledger, credit-limit/Credit-Hold enforcement, and consent-gated WhatsApp drafts.
 */
final class Crm
{
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function createFarmer(PDO $pdo, ShopContext $ctx, array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new AppException('invalid_farmer', 'Farmer name is required', 422);
        }

        $farmerId = 'f_' . bin2hex(random_bytes(8));
        $mobile = trim((string) ($data['mobile'] ?? ''));
        $village = trim((string) ($data['village'] ?? ''));
        $lang = (($data['preferred_language'] ?? 'en') === 'hi') ? 'hi' : 'en';
        $crops = trim((string) ($data['crops'] ?? ''));
        $acreage = max(0.0, round((float) ($data['acreage'] ?? 0), 2));
        $consent = !empty($data['consent_whatsapp']) ? 1 : 0;
        $limit = max(0.0, round((float) ($data['credit_limit'] ?? 0), 2));
        $balance = max(0.0, round((float) ($data['udhaar_balance'] ?? 0), 2));
        $hold = self::computeCreditHold($balance, $limit);

        $pdo->prepare(
            'INSERT INTO farmers
             (farmer_id, shop_id, name, mobile, village, preferred_language, crops, acreage,
              consent_whatsapp, credit_limit, udhaar_balance, credit_hold)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $farmerId,
            $ctx->shopId,
            $name,
            $mobile,
            $village,
            $lang,
            $crops,
            $acreage,
            $consent,
            $limit,
            $balance,
            $hold,
        ]);

        return self::fetchFarmer($pdo, $ctx, $farmerId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function updateFarmer(PDO $pdo, ShopContext $ctx, string $farmerId, array $data): array
    {
        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $farmerId, $data): array {
            $existing = self::lockFarmer($tx, $ctx, $farmerId);
            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $existing['name'];
            if ($name === '') {
                throw new AppException('invalid_farmer', 'Farmer name cannot be empty', 422);
            }

            $mobile = array_key_exists('mobile', $data) ? trim((string) $data['mobile']) : (string) $existing['mobile'];
            $village = array_key_exists('village', $data) ? trim((string) $data['village']) : (string) $existing['village'];
            $lang = array_key_exists('preferred_language', $data)
                ? (($data['preferred_language'] === 'hi') ? 'hi' : 'en')
                : (string) $existing['preferred_language'];
            $crops = array_key_exists('crops', $data) ? trim((string) $data['crops']) : (string) $existing['crops'];
            $acreage = array_key_exists('acreage', $data) ? max(0.0, round((float) $data['acreage'], 2)) : (float) $existing['acreage'];
            $consent = array_key_exists('consent_whatsapp', $data)
                ? (!empty($data['consent_whatsapp']) ? 1 : 0)
                : (int) $existing['consent_whatsapp'];
            $limit = array_key_exists('credit_limit', $data)
                ? max(0.0, round((float) $data['credit_limit'], 2))
                : (float) $existing['credit_limit'];

            $hold = self::computeCreditHold((float) $existing['udhaar_balance'], $limit);

            $tx->prepare(
                'UPDATE farmers
                 SET name = ?, mobile = ?, village = ?, preferred_language = ?, crops = ?,
                     acreage = ?, consent_whatsapp = ?, credit_limit = ?, credit_hold = ?
                 WHERE shop_id = ? AND farmer_id = ?'
            )->execute([
                $name,
                $mobile,
                $village,
                $lang,
                $crops,
                $acreage,
                $consent,
                $limit,
                $hold,
                $ctx->shopId,
                $farmerId,
            ]);

            return self::fetchFarmer($tx, $ctx, $farmerId);
        });
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public static function listFarmers(
        PDO $pdo,
        ShopContext $ctx,
        ?string $query = null,
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        $limit = max(1, min(100, $limit));
        $params = [$ctx->shopId];
        $where = ['shop_id = ?'];

        $trimmed = $query !== null ? trim($query) : '';
        if ($trimmed !== '') {
            $like = '%' . $trimmed . '%';
            $where[] = '(name LIKE ? OR mobile LIKE ? OR village LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($cursor !== null && $cursor !== '') {
            $decoded = base64_decode($cursor, true);
            if ($decoded !== false && $decoded !== '') {
                $where[] = 'farmer_id > ?';
                $params[] = $decoded;
            }
        }

        $stmt = $pdo->prepare(
            'SELECT farmer_id, shop_id, name, mobile, village, preferred_language, crops, acreage,
                    consent_whatsapp, credit_limit, udhaar_balance, credit_hold, created_at
             FROM farmers
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY farmer_id ASC
             LIMIT ' . ($limit + 1)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row = self::castFarmerRow($row);
        }
        unset($row);

        return Http::cursor($rows, $limit, 'farmer_id');
    }

    /**
     * @return array<string, mixed>
     */
    public static function getFarmerWithLedger(PDO $pdo, ShopContext $ctx, string $farmerId): array
    {
        $farmer = self::fetchFarmer($pdo, $ctx, $farmerId);
        $stmt = $pdo->prepare(
            'SELECT entry_id, farmer_id, bill_id, type, mode, amount, balance_after, note, created_at
             FROM udhaar_entries
             WHERE shop_id = ? AND farmer_id = ?
             ORDER BY created_at DESC, entry_id DESC
             LIMIT 100'
        );
        $stmt->execute([$ctx->shopId, $farmerId]);
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($entries as &$entry) {
            $entry['amount'] = (float) $entry['amount'];
            $entry['balance_after'] = (float) $entry['balance_after'];
        }
        unset($entry);

        $farmer['ledger'] = $entries;
        return $farmer;
    }

    /**
     * Checks remaining credit limit if $additional Udhaar were added; throws 409 credit_hold if exceeded.
     */
    public static function checkCreditLimit(PDO $pdo, ShopContext $ctx, string $farmerId, float $additional): float
    {
        $farmer = $pdo->inTransaction()
            ? self::lockFarmer($pdo, $ctx, $farmerId)
            : self::fetchFarmer($pdo, $ctx, $farmerId);

        $limit = (float) $farmer['credit_limit'];
        $balance = (float) $farmer['udhaar_balance'];
        $projected = round($balance + $additional, 2);

        if ((int) $farmer['credit_hold'] === 1 || $projected > $limit) {
            throw new AppException('credit_hold', 'Farmer has reached credit limit (Credit Hold)', 409);
        }

        return max(0.0, round($limit - $projected, 2));
    }

    /**
     * Atomically applies a charge (+), repayment (-), or reversal (-) to Udhaar ledger & syncs credit_hold.
     */
    public static function applyLedgerDelta(
        PDO $pdo,
        ShopContext $ctx,
        string $farmerId,
        float $delta,
        ?string $billId,
        string $type,
        string $mode,
        string $note,
    ): float {
        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $farmerId, $delta, $billId, $type, $mode, $note): float {
            $farmer = self::lockFarmer($tx, $ctx, $farmerId);
            $limit = (float) $farmer['credit_limit'];
            $balance = (float) $farmer['udhaar_balance'];
            $newBalance = max(0.0, round($balance + $delta, 2));

            if ($delta > 0 && ((int) $farmer['credit_hold'] === 1 || $newBalance > $limit)) {
                throw new AppException('credit_hold', 'Farmer has reached credit limit (Credit Hold)', 409);
            }

            $hold = self::computeCreditHold($newBalance, $limit);
            $tx->prepare('UPDATE farmers SET udhaar_balance = ?, credit_hold = ? WHERE shop_id = ? AND farmer_id = ?')
                ->execute([$newBalance, $hold, $ctx->shopId, $farmerId]);

            $tx->prepare(
                'INSERT INTO udhaar_entries (entry_id, shop_id, farmer_id, bill_id, type, mode, amount, balance_after, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                'ud_' . bin2hex(random_bytes(8)),
                $ctx->shopId,
                $farmerId,
                $billId,
                $type,
                $mode,
                round(abs($delta), 2),
                $newBalance,
                $note,
            ]);

            return max(0.0, round($limit - $newBalance, 2));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function recordRepayment(
        PDO $pdo,
        ShopContext $ctx,
        string $farmerId,
        float $amount,
        string $mode = 'cash',
        string $note = '',
    ): array {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new AppException('invalid_repayment', 'Repayment amount must be positive', 422);
        }

        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['cash', 'upi'], true)) {
            throw new AppException('invalid_repayment_mode', 'Repayment mode must be cash or upi', 422);
        }

        return Database::runTransaction($pdo, function (PDO $tx) use ($ctx, $farmerId, $amount, $mode, $note): array {
            $label = $note !== '' ? $note : (strtoupper($mode) . ' repayment');
            self::applyLedgerDelta($tx, $ctx, $farmerId, -$amount, null, 'repayment', $mode, $label);
            $farmer = self::fetchFarmer($tx, $ctx, $farmerId);

            $tx->prepare(
                "INSERT INTO outbox_events (shop_id, event_type, payload_json, status)
                 VALUES (?, 'udhaar.repayment', ?, 'pending')"
            )->execute([
                $ctx->shopId,
                json_encode([
                    'farmer_id' => $farmerId,
                    'amount' => $amount,
                    'mode' => $mode,
                    'balance_after' => (float) $farmer['udhaar_balance'],
                    'at' => date('Y-m-d H:i:s'),
                ], JSON_THROW_ON_ERROR),
            ]);

            return $farmer;
        });
    }

    public static function syncCreditHold(PDO $pdo, ShopContext $ctx, string $farmerId): int
    {
        $farmer = self::fetchFarmer($pdo, $ctx, $farmerId);
        $hold = self::computeCreditHold((float) $farmer['udhaar_balance'], (float) $farmer['credit_limit']);
        $pdo->prepare('UPDATE farmers SET credit_hold = ? WHERE shop_id = ? AND farmer_id = ?')
            ->execute([$hold, $ctx->shopId, $farmerId]);
        return $hold;
    }

    /**
     * Generates a consent-gated WhatsApp reminder draft (wa.me deep link) in outbox_events.
     *
     * @return array<string, mixed>
     */
    public static function queueReminder(
        PDO $pdo,
        ShopContext $ctx,
        string $farmerId,
        ?string $note = null,
    ): array {
        $farmer = self::fetchFarmer($pdo, $ctx, $farmerId);
        if ((int) $farmer['consent_whatsapp'] !== 1) {
            throw new AppException('consent_required', 'Farmer has not opted in for WhatsApp reminders', 422);
        }
        $balance = (float) $farmer['udhaar_balance'];
        if ($balance <= 0) {
            throw new AppException('no_udhaar_due', 'Farmer has zero outstanding Udhaar balance', 422);
        }

        $shopStmt = $pdo->prepare('SELECT name FROM shops WHERE shop_id = ? LIMIT 1');
        $shopStmt->execute([$ctx->shopId]);
        $shopName = (string) ($shopStmt->fetchColumn() ?: 'Krushi Kendra');

        $text = $farmer['preferred_language'] === 'hi'
            ? sprintf(
                "नमस्ते %s जी, %s पर आपका बकाया उधार ₹%.2f है। कृपया सुविधा अनुसार भुगतान करें।%s",
                $farmer['name'],
                $shopName,
                $balance,
                $note ? " ({$note})" : ''
            )
            : sprintf(
                "Namaste %s, your Udhaar balance at %s is Rs %.2f. Kindly settle at your convenience.%s",
                $farmer['name'],
                $shopName,
                $balance,
                $note ? " ({$note})" : ''
            );

        $digits = preg_replace('/\D+/', '', (string) $farmer['mobile']) ?? '';
        if (strlen($digits) === 10) {
            $digits = '91' . $digits;
        }
        $waUrl = 'https://wa.me/' . $digits . '?text=' . rawurlencode($text);

        $payload = [
            'farmer_id' => $farmerId,
            'farmer_name' => $farmer['name'],
            'mobile' => $farmer['mobile'],
            'udhaar_balance' => $balance,
            'text' => $text,
            'wa_url' => $waUrl,
        ];

        $pdo->prepare(
            "INSERT INTO outbox_events (shop_id, event_type, payload_json, status)
             VALUES (?, 'udhaar.reminder', ?, 'draft_ready')"
        )->execute([$ctx->shopId, json_encode($payload, JSON_THROW_ON_ERROR)]);

        return $payload + ['event_id' => (int) $pdo->lastInsertId(), 'status' => 'draft_ready'];
    }

    private static function computeCreditHold(float $balance, float $limit): int
    {
        if ($balance <= 0.0) {
            return 0;
        }
        return ($limit <= 0.0 || $balance >= $limit) ? 1 : 0;
    }

    /**
     * @return array<string, mixed>
     */
    private static function lockFarmer(PDO $tx, ShopContext $ctx, string $farmerId): array
    {
        $stmt = $tx->prepare(
            'SELECT farmer_id, shop_id, name, mobile, village, preferred_language, crops, acreage,
                    consent_whatsapp, credit_limit, udhaar_balance, credit_hold, created_at
             FROM farmers WHERE shop_id = ? AND farmer_id = ? FOR UPDATE'
        );
        $stmt->execute([$ctx->shopId, $farmerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new AppException('farmer_not_found', "Farmer {$farmerId} not found", 404);
        }
        return self::castFarmerRow($row);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fetchFarmer(PDO $pdo, ShopContext $ctx, string $farmerId): array
    {
        $stmt = $pdo->prepare(
            'SELECT farmer_id, shop_id, name, mobile, village, preferred_language, crops, acreage,
                    consent_whatsapp, credit_limit, udhaar_balance, credit_hold, created_at
             FROM farmers WHERE shop_id = ? AND farmer_id = ? LIMIT 1'
        );
        $stmt->execute([$ctx->shopId, $farmerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new AppException('farmer_not_found', "Farmer {$farmerId} not found", 404);
        }
        return self::castFarmerRow($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function castFarmerRow(array $row): array
    {
        $row['acreage'] = (float) $row['acreage'];
        $row['consent_whatsapp'] = (int) $row['consent_whatsapp'];
        $row['credit_limit'] = (float) $row['credit_limit'];
        $row['udhaar_balance'] = (float) $row['udhaar_balance'];
        $row['credit_hold'] = (int) $row['credit_hold'];
        return $row;
    }
}
