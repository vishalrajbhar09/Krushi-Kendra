<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\Domain\Automations;
use KrushiKendra\Domain\Reports;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Dashboard, alerts, financial reports, expenses, and lazy automations endpoints.
 */
final class ReportController
{
    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function dashboard(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $date = trim((string) ($query['date'] ?? date('Y-m-d')));
        return Reports::dashboard($pdo, $ctx, $date);
    }

    /**
     * @return array<string, mixed>
     */
    public static function alerts(PDO $pdo, ShopContext $ctx): array
    {
        return Reports::alerts($pdo, $ctx);
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function reports(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $from = trim((string) ($query['from'] ?? date('Y-m-01')));
        $to = trim((string) ($query['to'] ?? date('Y-m-d')));
        return Reports::financialReport($pdo, $ctx, $from, $to);
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function exportCsv(PDO $pdo, ShopContext $ctx, array $query): array
    {
        $from = trim((string) ($query['from'] ?? date('Y-m-01')));
        $to = trim((string) ($query['to'] ?? date('Y-m-d')));
        return [
            'filename' => "krushi-kendra-report-{$from}-to-{$to}.csv",
            'csv' => Reports::exportCsv($pdo, $ctx, $from, $to),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function addExpense(PDO $pdo, ShopContext $ctx, array $body): array
    {
        return Reports::addExpense($pdo, $ctx, $body);
    }

    /**
     * @return array<string, mixed>
     */
    public static function automationsIndex(PDO $pdo, ShopContext $ctx): array
    {
        return [
            'settings' => Automations::listSettings($pdo, $ctx),
            'expiry_guard' => Automations::expiryGuardStatus($pdo, $ctx),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function automationsToggle(PDO $pdo, ShopContext $ctx, string $key, array $body): array
    {
        return Automations::toggleSetting($pdo, $ctx, $key, !empty($body['enabled']));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function automationsRun(PDO $pdo, ShopContext $ctx, array $body): array
    {
        $date = isset($body['date']) ? (string) $body['date'] : null;
        return Automations::runOnRequest($pdo, $ctx, $date);
    }
}
