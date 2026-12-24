<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Domain;

use PDO;

/**
 * Cross-shop analytics, sync health, and conflict journal queries.
 */
final class Dashboards
{
    /**
     * @return array{net_sales: float, bills_count: int, udhaar_outstanding: float, active_shops: int, conflicts_open: int}
     */
    public static function overview(PDO $pdo): array
    {
        $sales = $pdo->query(
            'SELECT COALESCE(SUM(gross), 0) AS net_sales,
                    COALESCE(SUM(bills_count), 0) AS bills_count,
                    COALESCE(SUM(udhaar_added) - SUM(udhaar_repaid), 0) AS udhaar_outstanding
             FROM shop_daily_sales'
        )->fetch();

        $activeShops = (int) $pdo->query("SELECT COUNT(*) FROM shops WHERE status = 'active'")->fetchColumn();
        $conflictsOpen = (int) $pdo->query('SELECT COUNT(*) FROM sync_events WHERE conflict_flag = 1')->fetchColumn();

        return [
            'net_sales' => round((float) ($sales['net_sales'] ?? 0), 2),
            'bills_count' => (int) ($sales['bills_count'] ?? 0),
            'udhaar_outstanding' => round((float) ($sales['udhaar_outstanding'] ?? 0), 2),
            'active_shops' => $activeShops,
            'conflicts_open' => $conflictsOpen,
        ];
    }

    /**
     * @return array<int, array{day: string, gross: float, bills: int}>
     */
    public static function salesTrend(PDO $pdo, string $from, string $to): array
    {
        $stmt = $pdo->prepare(
            'SELECT day, ROUND(SUM(gross), 2) AS gross, SUM(bills_count) AS bills
             FROM shop_daily_sales
             WHERE day BETWEEN ? AND ?
             GROUP BY day
             ORDER BY day ASC'
        );
        $stmt->execute([$from, $to]);

        return array_map(
            static fn (array $r): array => [
                'day' => (string) $r['day'],
                'gross' => (float) $r['gross'],
                'bills' => (int) $r['bills'],
            ],
            $stmt->fetchAll()
        );
    }

    /**
     * @return array<int, array{shop_id: string, name: string, net_sales: float, bills: int, last_sync_at: ?string, status: string}>
     */
    public static function shopLeague(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT s.shop_id, s.name, s.last_sync_at, s.status,
                    COALESCE(SUM(d.gross), 0) AS net_sales,
                    COALESCE(SUM(d.bills_count), 0) AS bills
             FROM shops s
             LEFT JOIN shop_daily_sales d ON d.shop_id = s.shop_id
             GROUP BY s.shop_id, s.name, s.last_sync_at, s.status
             ORDER BY net_sales DESC, s.shop_id ASC'
        )->fetchAll();

        return array_map(
            static fn (array $r): array => [
                'shop_id' => (string) $r['shop_id'],
                'name' => (string) $r['name'],
                'net_sales' => round((float) $r['net_sales'], 2),
                'bills' => (int) $r['bills'],
                'last_sync_at' => $r['last_sync_at'] !== null ? (string) $r['last_sync_at'] : null,
                'status' => (string) $r['status'],
            ],
            $rows
        );
    }

    /**
     * @return array<int, array{label: string, gross: float, pct: float}>
     */
    public static function categoryShare(PDO $pdo, string $from, string $to): array
    {
        return self::shareByColumn($pdo, 'category', $from, $to);
    }

    /**
     * @return array<int, array{label: string, gross: float, pct: float}>
     */
    public static function brandShare(PDO $pdo, string $from, string $to): array
    {
        return self::shareByColumn($pdo, 'brand', $from, $to);
    }

    /**
     * @return array<int, array{label: string, gross: float, pct: float}>
     */
    private static function shareByColumn(PDO $pdo, string $column, string $from, string $to): array
    {
        $col = $column === 'brand' ? 'brand' : 'category';
        $stmt = $pdo->prepare(
            "SELECT {$col} AS label, ROUND(SUM(gross), 2) AS gross
             FROM shop_daily_sales
             WHERE day BETWEEN ? AND ?
             GROUP BY {$col}
             HAVING SUM(gross) > 0
             ORDER BY gross DESC, label ASC"
        );
        $stmt->execute([$from, $to]);
        $rows = $stmt->fetchAll();

        $total = 0.0;
        foreach ($rows as $r) {
            $total += (float) $r['gross'];
        }

        return array_map(
            static fn (array $r): array => [
                'label' => (string) $r['label'],
                'gross' => (float) $r['gross'],
                'pct' => $total > 0.0 ? round(((float) $r['gross'] / $total) * 100.0, 1) : 0.0,
            ],
            $rows
        );
    }

    /**
     * @return array<int, array{shop_id: string, name: string, status: string, last_sync_at: ?string, events_ingested: int, conflicts: int}>
     */
    public static function syncHealth(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT s.shop_id, s.name, s.status, s.last_sync_at,
                    COUNT(e.id) AS events_ingested,
                    COALESCE(SUM(e.conflict_flag), 0) AS conflicts
             FROM shops s
             LEFT JOIN sync_events e ON e.shop_id = s.shop_id
             GROUP BY s.shop_id, s.name, s.status, s.last_sync_at
             ORDER BY s.shop_id ASC'
        )->fetchAll();

        return array_map(
            static fn (array $r): array => [
                'shop_id' => (string) $r['shop_id'],
                'name' => (string) $r['name'],
                'status' => (string) $r['status'],
                'last_sync_at' => $r['last_sync_at'] !== null ? (string) $r['last_sync_at'] : null,
                'events_ingested' => (int) $r['events_ingested'],
                'conflicts' => (int) $r['conflicts'],
            ],
            $rows
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function conflictJournal(PDO $pdo, int $limit = 50): array
    {
        $safeLimit = max(1, min(200, $limit));
        $stmt = $pdo->prepare(
            'SELECT e.id, e.event_id, e.shop_id, s.name AS shop_name, e.event_type,
                    e.client_bill_id, e.conflict_reason, e.received_at, e.payload_json
             FROM sync_events e
             LEFT JOIN shops s ON s.shop_id = e.shop_id
             WHERE e.conflict_flag = 1
             ORDER BY e.received_at DESC, e.id DESC
             LIMIT ' . $safeLimit
        );
        $stmt->execute();

        return array_map(
            static fn (array $r): array => [
                'id' => (int) $r['id'],
                'event_id' => (int) $r['event_id'],
                'shop_id' => (string) $r['shop_id'],
                'shop_name' => (string) ($r['shop_name'] ?? $r['shop_id']),
                'event_type' => (string) $r['event_type'],
                'client_bill_id' => $r['client_bill_id'] !== null ? (string) $r['client_bill_id'] : null,
                'conflict_reason' => (string) ($r['conflict_reason'] ?? ''),
                'received_at' => (string) $r['received_at'],
                'payload' => json_decode((string) $r['payload_json'], true) ?: [],
            ],
            $stmt->fetchAll()
        );
    }
}
