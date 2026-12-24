<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\AppException;
use KrushiKendra\Domain\Backup;
use KrushiKendra\Http;
use KrushiKendra\Jobs;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Outbox/DLQ inspection, offline bill replay, and encrypted backup export endpoints.
 */
final class IntegrationController
{
    /**
     * @return array<string, mixed>
     */
    public static function outbox(PDO $pdo, ShopContext $ctx): array
    {
        return Jobs::listOutboxAndDlq($pdo, $ctx);
    }

    /**
     * Marks up to 100 outbox events as done for the authenticated shop.
     *
     * @param array<string, mixed> $body
     * @return array{acked: int}
     */
    public static function ack(PDO $pdo, ShopContext $ctx, array $body): array
    {
        $rawIds = $body['event_ids'] ?? null;
        if (!is_array($rawIds) || $rawIds === [] || count($rawIds) > 100) {
            throw new AppException('invalid_event_ids', 'event_ids must be a non-empty array of at most 100 integers', 422);
        }

        $ids = [];
        foreach ($rawIds as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new AppException('invalid_event_ids', 'All event_ids must be positive integers', 422);
            }
            $intId = (int) $id;
            if ($intId <= 0) {
                throw new AppException('invalid_event_ids', 'All event_ids must be positive integers', 422);
            }
            $ids[] = $intId;
        }

        $ids = array_values(array_unique($ids));
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "UPDATE outbox_events SET status = 'done' WHERE shop_id = ? AND event_id IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$ctx->shopId], $ids));

        return ['acked' => $stmt->rowCount()];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public static function replayBill(PDO $pdo, ShopContext $ctx, array $body, array $headers): array
    {
        $idemKey = Http::requireIdempotencyKey($headers);
        return Jobs::replayOfflineBill($pdo, $ctx, $body, $idemKey);
    }

    /**
     * @return array<string, mixed>
     */
    public static function backupStatus(PDO $pdo, ShopContext $ctx): array
    {
        return Backup::status($pdo, $ctx);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, raw: string, filename: string, content_type: string}
     */
    public static function backupExport(
        PDO $pdo,
        ShopContext $ctx,
        array $body,
        array $headers,
        array $query,
    ): array {
        $passphrase = (string) ($body['passphrase']
            ?? $headers['x-backup-passphrase']
            ?? $query['passphrase']
            ?? '');

        if (mb_strlen($passphrase) < 6) {
            throw new AppException('invalid_passphrase', 'Backup passphrase must be at least 6 characters', 422);
        }

        $buffer = '';
        Backup::exportEncrypted($pdo, $passphrase, static function (string $chunk) use (&$buffer): void {
            $buffer .= $chunk;
        });

        $filename = sprintf('krushi-kendra-%s-%s.kkbak', $ctx->shopId, date('Ymd-His'));
        return [
            'status' => 200,
            'raw' => $buffer,
            'filename' => $filename,
            'content_type' => 'application/octet-stream',
        ];
    }
}
