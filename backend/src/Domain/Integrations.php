<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\PrintForms;
use KrushiKendra\ShopContext;
use PDO;
use Throwable;

/**
 * Browser-initiated WhatsApp draft adapter (wa.me deep links + printable HTML; zero outbound HTTP).
 */
final class Integrations
{
    /**
     * @return array{text: string, wa_url: string, pdf_html: string}
     */
    public static function buildBillDraft(PDO $pdo, ShopContext $ctx, string $billId): array
    {
        $payload = PrintForms::buildPayload($pdo, $ctx, $billId);
        $a4 = $payload['a4'];
        $shopName = (string) $a4['shop']['name'];
        $billNo = (string) $a4['bill_no'];
        $total = (float) $a4['total'];
        $gstTotal = (float) $a4['gst_total'];

        $itemSummaries = [];
        foreach ($a4['items'] as $item) {
            $itemSummaries[] = sprintf('%s x%d (Rs %.2f)', $item['product_name'], $item['qty'], $item['line_total']);
        }

        $farmerName = $a4['farmer'] !== null ? (string) $a4['farmer']['name'] : 'Farmer';
        $mobile = $a4['farmer'] !== null ? (string) $a4['farmer']['mobile'] : '';

        $text = sprintf(
            "Namaste %s, Bill %s from %s: %s. GST: Rs %.2f, Total: Rs %.2f. Thank you!",
            $farmerName,
            $billNo,
            $shopName,
            implode(', ', $itemSummaries),
            $gstTotal,
            $total
        );

        $digits = preg_replace('/\D+/', '', $mobile) ?? '';
        if (strlen($digits) === 10) {
            $digits = '91' . $digits;
        }
        $waUrl = 'https://wa.me/' . $digits . '?text=' . rawurlencode($text);

        return [
            'text' => $text,
            'wa_url' => $waUrl,
            'pdf_html' => PrintForms::renderA4Invoice($pdo, $ctx, $billId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildReminderDraft(
        PDO $pdo,
        ShopContext $ctx,
        string $farmerId,
        ?string $note = null,
    ): array {
        return Crm::queueReminder($pdo, $ctx, $farmerId, $note);
    }

    /**
     * Attempts to prepare an outbox draft; failures never roll back committed bills and record backoff attempts.
     *
     * @return array{event_id: int, status: string, attempts: int, draft: ?array<string, mixed>}
     */
    public static function prepareOutboxDraft(
        PDO $pdo,
        ShopContext $ctx,
        int $eventId,
        ?callable $generator = null,
    ): array {
        $stmt = $pdo->prepare(
            'SELECT event_id, event_type, payload_json, attempts
             FROM outbox_events WHERE shop_id = ? AND event_id = ? LIMIT 1'
        );
        $stmt->execute([$ctx->shopId, $eventId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return ['event_id' => $eventId, 'status' => 'missing', 'attempts' => 0, 'draft' => null];
        }

        $payload = json_decode((string) $row['payload_json'], true) ?: [];
        try {
            if ($generator !== null) {
                $draft = $generator($payload);
            } elseif (!empty($payload['bill_id'])) {
                $draft = self::buildBillDraft($pdo, $ctx, (string) $payload['bill_id']);
            } elseif (!empty($payload['farmer_id'])) {
                $draft = self::buildReminderDraft($pdo, $ctx, (string) $payload['farmer_id']);
            } else {
                $draft = $payload;
            }

            $pdo->prepare("UPDATE outbox_events SET status = 'draft_ready', last_error = NULL WHERE shop_id = ? AND event_id = ?")
                ->execute([$ctx->shopId, $eventId]);

            return [
                'event_id' => $eventId,
                'status' => 'draft_ready',
                'attempts' => (int) $row['attempts'],
                'draft' => is_array($draft) ? $draft : null,
            ];
        } catch (Throwable $e) {
            $attempts = (int) $row['attempts'] + 1;
            $status = $attempts >= 3 ? 'dlq' : 'failed';
            $pdo->prepare(
                'UPDATE outbox_events
                 SET status = ?, attempts = ?, next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND), last_error = ?
                 WHERE shop_id = ? AND event_id = ?'
            )->execute([
                $status,
                $attempts,
                (int) (pow(2, $attempts) * 10),
                mb_substr($e->getMessage(), 0, 250),
                $ctx->shopId,
                $eventId,
            ]);

            return [
                'event_id' => $eventId,
                'status' => $status,
                'attempts' => $attempts,
                'draft' => null,
            ];
        }
    }
}
