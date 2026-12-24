<?php

declare(strict_types=1);

namespace KrushiKendra;

use KrushiKendra\Domain\Billing;
use PDO;
use Throwable;

/**
 * Request-triggered lazy job drain, outbox queue, DLQ handling, and offline bill replay.
 */
final class Jobs
{
    private const int THROTTLE_SECONDS = 60;
    private const int MAX_BATCH = 10;
    private const float MAX_SECONDS = 2.0;
    private const int MAX_ATTEMPTS = 3;

    /**
     * @param array<string, mixed> $payload
     */
    public static function enqueue(
        PDO $pdo,
        ShopContext $ctx,
        string $type,
        string $dedupKey,
        string $scheduledFor,
        array $payload,
    ): void {
        $pdo->prepare(
            "INSERT IGNORE INTO jobs (shop_id, job_type, dedup_key, payload_json, status, scheduled_for)
             VALUES (?, ?, ?, ?, 'pending', ?)"
        )->execute([
            $ctx->shopId,
            $type,
            $dedupKey,
            json_encode($payload, JSON_THROW_ON_ERROR),
            $scheduledFor,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function outboxEnqueue(
        PDO $pdo,
        ShopContext $ctx,
        string $eventType,
        array $payload,
        string $status = 'pending',
    ): int {
        $pdo->prepare(
            'INSERT INTO outbox_events (shop_id, event_type, payload_json, status)
             VALUES (?, ?, ?, ?)'
        )->execute([
            $ctx->shopId,
            $eventType,
            json_encode($payload, JSON_THROW_ON_ERROR),
            $status,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Replays a queued offline bill; surfaces billing.conflict in outbox_events on 409 credit_hold.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public static function replayOfflineBill(PDO $pdo, ShopContext $ctx, array $req, string $idemKey): array
    {
        try {
            return Billing::create($pdo, $ctx, $req, $idemKey);
        } catch (AppException $e) {
            if (in_array($e->code, ['credit_hold', 'expired_batch', 'out_of_stock'], true)) {
                self::outboxEnqueue($pdo, $ctx, 'billing.conflict', [
                    'reason' => $e->code,
                    'message' => $e->getMessage(),
                    'client_bill_id' => $req['client_bill_id'] ?? null,
                    'farmer_id' => $req['farmer_id'] ?? null,
                    'offline_created_at' => $req['offline_created_at'] ?? null,
                ], 'draft_ready');
            }
            throw $e;
        }
    }

    /**
     * Request-triggered lazy drain (no daemon/cron): throttled >=60s per shop, <=10 items / <=2s,
     * exponential backoff + jitter, DLQ after 3 attempts.
     */
    public static function drain(
        PDO $pdo,
        ShopContext $ctx,
        ?callable $handler = null,
        bool $force = false,
    ): int {
        if (!$force) {
            $throttleStmt = $pdo->prepare(
                'UPDATE shops
                 SET last_job_drain_at = NOW()
                 WHERE shop_id = ?
                   AND (last_job_drain_at IS NULL OR last_job_drain_at <= DATE_SUB(NOW(), INTERVAL ? SECOND))'
            );
            $throttleStmt->execute([$ctx->shopId, self::THROTTLE_SECONDS]);
            if ($throttleStmt->rowCount() === 0) {
                return 0;
            }
        } else {
            $pdo->prepare('UPDATE shops SET last_job_drain_at = NOW() WHERE shop_id = ?')
                ->execute([$ctx->shopId]);
        }

        $leaseOwner = 'drain_' . bin2hex(random_bytes(6));

        /** @var array<int, array<string, mixed>> $claimed */
        $claimed = Database::runTransaction($pdo, static function (PDO $tx) use ($ctx, $leaseOwner): array {
            $selectStmt = $tx->prepare(
                "SELECT job_id, shop_id, job_type, dedup_key, payload_json, attempts
                 FROM jobs
                 WHERE shop_id = ?
                   AND status IN ('pending', 'failed')
                   AND scheduled_for <= NOW()
                   AND (lease_until IS NULL OR lease_until < NOW())
                 ORDER BY scheduled_for ASC, job_id ASC
                 LIMIT " . self::MAX_BATCH . '
                 FOR UPDATE SKIP LOCKED'
            );
            $selectStmt->execute([$ctx->shopId]);
            $rows = $selectStmt->fetchAll(PDO::FETCH_ASSOC);

            if ($rows === []) {
                return [];
            }

            $leaseStmt = $tx->prepare(
                "UPDATE jobs
                 SET status = 'leased', lease_owner = ?, lease_until = DATE_ADD(NOW(), INTERVAL 30 SECOND)
                 WHERE job_id = ? AND shop_id = ?"
            );
            foreach ($rows as $row) {
                $leaseStmt->execute([$leaseOwner, $row['job_id'], $ctx->shopId]);
            }

            return $rows;
        });

        if ($claimed === []) {
            return 0;
        }

        $startedAt = microtime(true);
        $processed = 0;

        foreach ($claimed as $job) {
            if ((microtime(true) - $startedAt) >= self::MAX_SECONDS) {
                // Release unclaimed remainder back to pending
                $pdo->prepare(
                    "UPDATE jobs SET status = 'pending', lease_owner = NULL, lease_until = NULL
                     WHERE job_id = ? AND lease_owner = ?"
                )->execute([$job['job_id'], $leaseOwner]);
                continue;
            }

            $processed++;
            try {
                if ($handler !== null) {
                    $handler($job);
                } else {
                    self::defaultHandleJob($pdo, $ctx, $job);
                }

                $pdo->prepare(
                    "UPDATE jobs SET status = 'done', lease_owner = NULL, lease_until = NULL, last_error = NULL
                     WHERE job_id = ? AND shop_id = ?"
                )->execute([$job['job_id'], $ctx->shopId]);
            } catch (Throwable $e) {
                $attempts = (int) $job['attempts'] + 1;
                $err = mb_substr($e->getMessage(), 0, 250);

                if ($attempts >= self::MAX_ATTEMPTS) {
                    $pdo->prepare(
                        "UPDATE jobs
                         SET status = 'dlq', attempts = ?, lease_owner = NULL, lease_until = NULL, last_error = ?
                         WHERE job_id = ? AND shop_id = ?"
                    )->execute([$attempts, $err, $job['job_id'], $ctx->shopId]);
                } else {
                    $backoffSeconds = (int) (pow(2, $attempts) * 10) + random_int(1, 5);
                    $pdo->prepare(
                        "UPDATE jobs
                         SET status = 'failed', attempts = ?,
                             scheduled_for = DATE_ADD(NOW(), INTERVAL ? SECOND),
                             lease_owner = NULL, lease_until = NULL, last_error = ?
                         WHERE job_id = ? AND shop_id = ?"
                    )->execute([$attempts, $backoffSeconds, $err, $job['job_id'], $ctx->shopId]);
                }
            }
        }

        return $processed;
    }

    /**
     * @return array{outbox: array<int, array<string, mixed>>, jobs_dlq: array<int, array<string, mixed>>}
     */
    public static function listOutboxAndDlq(PDO $pdo, ShopContext $ctx): array
    {
        $outStmt = $pdo->prepare(
            'SELECT event_id, event_type, payload_json, status, attempts, next_attempt_at, last_error, created_at
             FROM outbox_events
             WHERE shop_id = ?
             ORDER BY created_at DESC, event_id DESC
             LIMIT 100'
        );
        $outStmt->execute([$ctx->shopId]);
        $outbox = $outStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($outbox as &$row) {
            $row['event_id'] = (int) $row['event_id'];
            $row['attempts'] = (int) $row['attempts'];
            $row['payload'] = json_decode((string) $row['payload_json'], true) ?: [];
            unset($row['payload_json']);
        }
        unset($row);

        $jobStmt = $pdo->prepare(
            "SELECT job_id, job_type, dedup_key, status, attempts, scheduled_for, last_error, created_at
             FROM jobs
             WHERE shop_id = ? AND status IN ('pending', 'failed', 'dlq')
             ORDER BY created_at DESC, job_id DESC
             LIMIT 50"
        );
        $jobStmt->execute([$ctx->shopId]);
        $jobs = $jobStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($jobs as &$j) {
            $j['job_id'] = (int) $j['job_id'];
            $j['attempts'] = (int) $j['attempts'];
        }
        unset($j);

        return [
            'outbox' => $outbox,
            'jobs_dlq' => $jobs,
        ];
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function defaultHandleJob(PDO $pdo, ShopContext $ctx, array $job): void
    {
        $payload = json_decode((string) ($job['payload_json'] ?? '{}'), true) ?: [];
        $jobType = (string) $job['job_type'];
        if ($jobType === 'noop') {
            return;
        }
        self::outboxEnqueue($pdo, $ctx, $jobType, is_array($payload) ? $payload : [], 'draft_ready');
    }
}
