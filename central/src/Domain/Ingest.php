<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Domain;

use KrushiKendra\Central\AppException;
use KrushiKendra\Central\Database;
use PDO;

/**
 * Idempotent sync/handshake ingestion with transactional shop_daily_sales rollups and conflict flagging.
 */
final class Ingest
{
    private const int MAX_BATCH_SIZE = 100;

    /**
     * @param array<int, array<string, mixed>> $batch
     * @return array{acked_event_ids: array<int, int>, central_cursor: int}
     */
    public static function handshake(PDO $pdo, string $shopId, int $lastEventId, array $batch): array
    {
        if (count($batch) > self::MAX_BATCH_SIZE) {
            throw new AppException('batch_too_large', 'Handshake batch cannot exceed 100 events', 422);
        }

        // Validate all events before mutating anything
        $normalized = [];
        foreach ($batch as $ev) {
            if (!is_array($ev)) {
                throw new AppException('invalid_event', 'Each outbox event must be an object', 422);
            }
            $rawId = $ev['event_id'] ?? null;
            if (!is_int($rawId) && !(is_string($rawId) && ctype_digit($rawId))) {
                throw new AppException('invalid_event', 'event_id must be a positive integer', 422);
            }
            $eventId = (int) $rawId;
            if ($eventId <= 0) {
                throw new AppException('invalid_event', 'event_id must be positive', 422);
            }
            $eventType = trim((string) ($ev['event_type'] ?? ''));
            $payloadJson = $ev['payload_json'] ?? null;
            if ($eventType === '' || !is_string($payloadJson)) {
                throw new AppException('invalid_event', 'event_type and string payload_json are required', 422);
            }
            $payload = json_decode($payloadJson, true);
            if (!is_array($payload)) {
                throw new AppException('invalid_event', 'payload_json must be valid JSON', 422);
            }

            $normalized[] = [
                'event_id' => $eventId,
                'event_type' => $eventType,
                'payload_json' => $payloadJson,
                'payload' => $payload,
                'created_at' => trim((string) ($ev['created_at'] ?? '')),
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['event_id'] <=> $b['event_id']);

        return Database::runTransaction($pdo, static function (PDO $tx) use ($shopId, $normalized): array {
            $shopStmt = $tx->prepare('SELECT shop_id, status FROM shops WHERE shop_id = ? FOR UPDATE');
            $shopStmt->execute([$shopId]);
            $shop = $shopStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($shop)) {
                throw new AppException('shop_not_found', "Shop {$shopId} not found", 404);
            }
            if ((string) $shop['status'] !== 'active') {
                throw new AppException('shop_inactive', "Shop {$shopId} is not active", 403);
            }

            $existsStmt = $tx->prepare('SELECT 1 FROM sync_events WHERE shop_id = ? AND event_id = ? LIMIT 1');
            $dupClientStmt = $tx->prepare(
                'SELECT 1 FROM sync_events WHERE shop_id = ? AND client_bill_id = ? LIMIT 1'
            );
            $insertEventStmt = $tx->prepare(
                'INSERT INTO sync_events
                 (event_id, shop_id, event_type, payload_json, client_bill_id, conflict_flag, conflict_reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $rollupStmt = $tx->prepare(
                'INSERT INTO shop_daily_sales
                 (shop_id, day, category, brand, qty, gross, gst_total, udhaar_added, udhaar_repaid, bills_count)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   qty = qty + VALUES(qty),
                   gross = gross + VALUES(gross),
                   gst_total = gst_total + VALUES(gst_total),
                   udhaar_added = udhaar_added + VALUES(udhaar_added),
                   udhaar_repaid = udhaar_repaid + VALUES(udhaar_repaid),
                   bills_count = bills_count + VALUES(bills_count)'
            );

            $acked = [];

            foreach ($normalized as $ev) {
                $eventId = $ev['event_id'];
                $eventType = $ev['event_type'];
                $payload = $ev['payload'];

                $existsStmt->execute([$shopId, $eventId]);
                if ($existsStmt->fetchColumn() !== false) {
                    $acked[] = $eventId;
                    continue;
                }

                $clientBillId = isset($payload['client_bill_id']) && trim((string) $payload['client_bill_id']) !== ''
                    ? trim((string) $payload['client_bill_id'])
                    : null;

                $conflictFlag = 0;
                $conflictReason = null;

                if ($clientBillId !== null) {
                    $dupClientStmt->execute([$shopId, $clientBillId]);
                    if ($dupClientStmt->fetchColumn() !== false) {
                        $conflictFlag = 1;
                        $conflictReason = 'duplicate_client_bill_id';
                    }
                }

                $udhaarAdded = round((float) ($payload['payment']['udhaar'] ?? $payload['udhaar_added'] ?? 0), 2);
                if ($conflictFlag === 0 && $eventType === 'bill.created' && $udhaarAdded > 0) {
                    $snap = $payload['credit_snapshot'] ?? null;
                    if (is_array($snap) && isset($snap['credit_limit'], $snap['udhaar_balance'])) {
                        $projected = round((float) $snap['udhaar_balance'] + $udhaarAdded, 2);
                        if ($projected > (float) $snap['credit_limit']) {
                            $conflictFlag = 1;
                            $conflictReason = 'credit_limit_breach';
                        }
                    }
                }

                $insertEventStmt->execute([
                    $eventId,
                    $shopId,
                    $eventType,
                    $ev['payload_json'],
                    $clientBillId,
                    $conflictFlag,
                    $conflictReason,
                ]);

                $day = self::extractDay($payload, $ev['created_at']);

                if ($eventType === 'bill.created') {
                    $lines = $payload['lines'] ?? null;
                    if (is_array($lines) && $lines !== []) {
                        foreach (array_values($lines) as $idx => $line) {
                            $qty = max(1, (int) ($line['qty'] ?? 1));
                            $rate = (float) ($line['rate'] ?? 0);
                            $amount = round((float) ($line['amount'] ?? ($qty * $rate)), 2);
                            $lineGst = $rate > 0
                                ? max(0.0, round($amount - ($qty * $rate), 2))
                                : round((float) ($payload['gst_total'] ?? 0) / max(1, count($lines)), 2);
                            $category = trim((string) ($line['category'] ?? 'General')) ?: 'General';
                            $brand = trim((string) ($line['brand'] ?? 'Other')) ?: 'Other';

                            $rollupStmt->execute([
                                $shopId,
                                $day,
                                $category,
                                $brand,
                                $qty,
                                $amount,
                                $lineGst,
                                $idx === 0 ? $udhaarAdded : 0.00,
                                0.00,
                                $idx === 0 ? 1 : 0,
                            ]);
                        }
                    } else {
                        $gross = round((float) ($payload['total'] ?? 0), 2);
                        $gst = round((float) ($payload['gst_total'] ?? 0), 2);
                        $rollupStmt->execute([
                            $shopId,
                            $day,
                            'General',
                            'Other',
                            1,
                            $gross,
                            $gst,
                            $udhaarAdded,
                            0.00,
                            1,
                        ]);
                    }
                } elseif ($eventType === 'udhaar.repayment') {
                    $repaid = round((float) ($payload['amount'] ?? 0), 2);
                    if ($repaid > 0) {
                        $rollupStmt->execute([
                            $shopId,
                            $day,
                            'Udhaar',
                            '—',
                            0,
                            0.00,
                            0.00,
                            0.00,
                            $repaid,
                            0,
                        ]);
                    }
                }

                $acked[] = $eventId;
            }

            $tx->prepare('UPDATE shops SET last_sync_at = NOW() WHERE shop_id = ?')->execute([$shopId]);

            $cursorStmt = $tx->prepare('SELECT COALESCE(MAX(event_id), 0) FROM sync_events WHERE shop_id = ?');
            $cursorStmt->execute([$shopId]);
            $cursor = (int) $cursorStmt->fetchColumn();

            return [
                'acked_event_ids' => $acked,
                'central_cursor' => $cursor,
            ];
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function extractDay(array $payload, string $fallbackCreatedAt): string
    {
        $raw = (string) ($payload['billed_at'] ?? $payload['at'] ?? $fallbackCreatedAt);
        $candidate = substr(trim($raw), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidate) === 1) {
            return $candidate;
        }
        return date('Y-m-d');
    }
}
