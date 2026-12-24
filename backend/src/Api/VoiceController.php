<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\Domain\Assistant;
use KrushiKendra\Domain\Integrations;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Voice/text enquiry and bill WhatsApp draft endpoints.
 */
final class VoiceController
{
    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function query(PDO $pdo, ShopContext $ctx, array $body): array
    {
        $question = (string) ($body['question'] ?? $body['query'] ?? '');
        $lang = (string) ($body['lang'] ?? 'en');
        return Assistant::answerEnquiry($pdo, $ctx, $question, $lang);
    }

    /**
     * @return array<string, mixed>
     */
    public static function billWhatsappDraft(PDO $pdo, ShopContext $ctx, string $billId): array
    {
        return Integrations::buildBillDraft($pdo, $ctx, $billId);
    }
}
