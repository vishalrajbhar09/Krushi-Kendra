<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Api;

use KrushiKendra\Central\Domain\Dashboards;
use PDO;

/**
 * Admin dashboard and sync health endpoints.
 */
final class ReportController
{
    /**
     * @return array<string, mixed>
     */
    public static function overview(PDO $pdo): array
    {
        return Dashboards::overview($pdo);
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function salesTrend(PDO $pdo, array $query): array
    {
        [$from, $to] = self::dateRange($query);
        return ['from' => $from, 'to' => $to, 'items' => Dashboards::salesTrend($pdo, $from, $to)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function shopLeague(PDO $pdo): array
    {
        return ['items' => Dashboards::shopLeague($pdo)];
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function categoryShare(PDO $pdo, array $query): array
    {
        [$from, $to] = self::dateRange($query);
        return ['from' => $from, 'to' => $to, 'items' => Dashboards::categoryShare($pdo, $from, $to)];
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function brandShare(PDO $pdo, array $query): array
    {
        [$from, $to] = self::dateRange($query);
        return ['from' => $from, 'to' => $to, 'items' => Dashboards::brandShare($pdo, $from, $to)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function syncHealth(PDO $pdo): array
    {
        return ['items' => Dashboards::syncHealth($pdo)];
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function conflicts(PDO $pdo, array $query): array
    {
        $limit = isset($query['limit']) ? (int) $query['limit'] : 50;
        return ['items' => Dashboards::conflictJournal($pdo, $limit)];
    }

    /**
     * @param array<string, string> $query
     * @return array{0: string, 1: string}
     */
    private static function dateRange(array $query): array
    {
        $from = isset($query['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $query['from']) === 1
            ? $query['from']
            : date('Y-m-d', strtotime('-29 days'));
        $to = isset($query['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $query['to']) === 1
            ? $query['to']
            : date('Y-m-d');
        return [$from, $to];
    }
}
