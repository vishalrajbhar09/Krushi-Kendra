<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\Domain\Crm;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Farmer CRM, Udhaar repayment, and consent-gated WhatsApp reminder draft endpoints.
 */
final class FarmerController
{
    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function index(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $q = isset($query['q']) ? (string) $query['q'] : null;
        $cursor = isset($query['cursor']) ? (string) $query['cursor'] : null;
        $limit = isset($query['limit']) ? (int) $query['limit'] : 50;

        return Crm::listFarmers($pdo, $ctx, $q, $cursor, $limit);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function create(PDO $pdo, ShopContext $ctx, array $body): array
    {
        return Crm::createFarmer($pdo, $ctx, $body);
    }

    /**
     * @return array<string, mixed>
     */
    public static function show(PDO $pdo, ShopContext $ctx, string $farmerId): array
    {
        return Crm::getFarmerWithLedger($pdo, $ctx, $farmerId);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function update(PDO $pdo, ShopContext $ctx, string $farmerId, array $body): array
    {
        return Crm::updateFarmer($pdo, $ctx, $farmerId, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function repayment(PDO $pdo, ShopContext $ctx, string $farmerId, array $body): array
    {
        $amount = (float) ($body['amount'] ?? 0);
        $mode = (string) ($body['mode'] ?? 'cash');
        $note = (string) ($body['note'] ?? '');

        return Crm::recordRepayment($pdo, $ctx, $farmerId, $amount, $mode, $note);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function reminder(PDO $pdo, ShopContext $ctx, string $farmerId, array $body): array
    {
        $note = isset($body['note']) ? (string) $body['note'] : null;
        return Crm::queueReminder($pdo, $ctx, $farmerId, $note);
    }
}
