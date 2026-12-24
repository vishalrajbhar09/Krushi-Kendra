<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Api;

use KrushiKendra\Central\Auth;
use KrushiKendra\Central\Domain\Ingest;
use PDO;

/**
 * Sync handshake ingestion endpoint (/api/sync/handshake).
 */
final class IngestController
{
    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public static function handshake(PDO $pdo, array $body, array $headers): array
    {
        $shopId = trim((string) ($body['shop_id'] ?? ''));
        $token = Auth::bearerFromHeaders($headers);
        Auth::verifyShopToken($pdo, $shopId, $token);

        $lastEventId = (int) ($body['last_event_id'] ?? 0);
        $batch = is_array($body['outbox_batch'] ?? null) ? $body['outbox_batch'] : [];

        return Ingest::handshake($pdo, $shopId, $lastEventId, $batch);
    }
}
