<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Domain;

use KrushiKendra\Central\AppException;
use PDO;

/**
 * Multi-brand product catalog, active schemes, and regional distributor directory.
 */
final class Catalog
{
    /**
     * List catalog products across BOTH company and competitor brands.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listProducts(PDO $pdo, ?string $brandId = null): array
    {
        $sql = "SELECT p.product_id, p.name, p.brand_id, b.name AS brand_name,
                       p.category, p.gst_rate, p.mrp, p.sale_price, p.is_company_brand,
                       EXISTS (
                           SELECT 1 FROM schemes s
                           WHERE s.highlight_eligible = 1
                             AND CURDATE() BETWEEN s.starts_on AND s.ends_on
                             AND (
                                 (s.scope_type = 'brand' AND s.scope_id = p.brand_id)
                                 OR (s.scope_type = 'product' AND s.scope_id = p.product_id)
                             )
                       ) AS highlighted
                FROM company_products p
                JOIN brands b ON b.brand_id = p.brand_id";

        $params = [];
        if ($brandId !== null && trim($brandId) !== '') {
            $sql .= ' WHERE p.brand_id = ?';
            $params[] = trim($brandId);
        }
        $sql .= ' ORDER BY p.is_company_brand DESC, p.name ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(
            static fn (array $r): array => [
                'product_id' => (string) $r['product_id'],
                'name' => (string) $r['name'],
                'brand_id' => (string) $r['brand_id'],
                'brand_name' => (string) $r['brand_name'],
                'category' => (string) $r['category'],
                'gst_rate' => (float) $r['gst_rate'],
                'mrp' => (float) $r['mrp'],
                'sale_price' => (float) $r['sale_price'],
                'is_company_brand' => (int) $r['is_company_brand'] === 1,
                'highlighted' => (int) $r['highlighted'] === 1,
            ],
            $stmt->fetchAll()
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listSchemes(PDO $pdo, ?string $audience = null): array
    {
        $audienceFilter = ($audience !== null && trim($audience) !== '') ? trim($audience) : null;
        if ($audienceFilter !== null && !in_array($audienceFilter, ['shop', 'farmer'], true)) {
            throw new AppException('invalid_audience', 'Audience must be shop or farmer', 422);
        }

        $sql = 'SELECT scheme_id, title, scope_type, scope_id, scheme_type, value, starts_on, ends_on,
                       highlight_eligible, audience, (CURDATE() BETWEEN starts_on AND ends_on) AS is_active
                FROM schemes';
        $params = [];
        if ($audienceFilter !== null) {
            $sql .= ' WHERE audience = ?';
            $params[] = $audienceFilter;
        }
        $sql .= ' ORDER BY starts_on DESC, scheme_id ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        return array_map(
            static fn (array $r): array => [
                'scheme_id' => (string) $r['scheme_id'],
                'title' => (string) $r['title'],
                'scope_type' => (string) $r['scope_type'],
                'scope_id' => (string) $r['scope_id'],
                'scheme_type' => (string) $r['scheme_type'],
                'value' => (float) $r['value'],
                'starts_on' => (string) $r['starts_on'],
                'ends_on' => (string) $r['ends_on'],
                'highlight_eligible' => (int) $r['highlight_eligible'] === 1,
                'audience' => (string) $r['audience'],
                'is_active' => (int) $r['is_active'] === 1,
            ],
            $rows
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listDistributors(PDO $pdo, ?string $region = null, ?string $brandId = null): array
    {
        $sql = 'SELECT distributor_id, name, type, region, brands_json FROM distributors';
        $params = [];
        if ($region !== null && trim($region) !== '') {
            $sql .= ' WHERE LOWER(region) = LOWER(?)';
            $params[] = trim($region);
        }
        $sql .= ' ORDER BY type ASC, name ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $brandFilter = $brandId !== null && trim($brandId) !== '' ? trim($brandId) : null;
        $out = [];
        foreach ($rows as $r) {
            $brands = json_decode((string) $r['brands_json'], true);
            if (!is_array($brands)) {
                $brands = [];
            }
            if ($brandFilter !== null && !in_array($brandFilter, $brands, true)) {
                continue;
            }
            $out[] = [
                'distributor_id' => (string) $r['distributor_id'],
                'name' => (string) $r['name'],
                'type' => (string) $r['type'],
                'region' => (string) $r['region'],
                'brands' => array_values(array_map('strval', $brands)),
            ];
        }

        return $out;
    }
}
