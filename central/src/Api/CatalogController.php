<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Api;

use KrushiKendra\Central\Domain\Catalog;
use PDO;

/**
 * Multi-brand catalog, schemes, distributors, and future order pooling 501 stub.
 */
final class CatalogController
{
    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function products(PDO $pdo, array $query): array
    {
        $brandId = isset($query['brand_id']) ? (string) $query['brand_id'] : null;
        return ['items' => Catalog::listProducts($pdo, $brandId)];
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function schemes(PDO $pdo, array $query = []): array
    {
        $audience = isset($query['audience']) ? (string) $query['audience'] : null;
        return ['items' => Catalog::listSchemes($pdo, $audience)];
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public static function distributors(PDO $pdo, array $query): array
    {
        $region = isset($query['region']) ? (string) $query['region'] : null;
        $brandId = isset($query['brand_id']) ? (string) $query['brand_id'] : null;
        return ['items' => Catalog::listDistributors($pdo, $region, $brandId)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function orderPoolStub(): array
    {
        return [
            'error' => [
                'code' => 'not_implemented',
                'message' => 'Central bulk order pooling & dispatch routing is reserved for Phase 2.',
                'request_id' => bin2hex(random_bytes(8)),
                'retryable' => false,
            ],
            'contract' => [
                'endpoint' => '/api/orders/pool',
                'method' => 'POST',
                'request' => [
                    'region' => 'string',
                    'distributor_id' => 'string',
                    'lines' => [['shop_id' => 'string', 'product_id' => 'string', 'qty' => 'int']],
                ],
                'response' => [
                    'pool_batch_id' => 'string',
                    'status' => 'queued | dispatched',
                    'estimated_margin_pct' => 'number',
                ],
            ],
        ];
    }
}
