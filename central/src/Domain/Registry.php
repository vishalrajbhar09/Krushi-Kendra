<?php

declare(strict_types=1);

namespace KrushiKendra\Central\Domain;

use KrushiKendra\Central\AppException;
use KrushiKendra\Central\Auth;
use KrushiKendra\Central\Database;
use PDO;

/**
 * Shop provisioning and GSTIN-matched central_token issuance.
 */
final class Registry
{
    /**
     * Matches an existing provisioned shop row by GSTIN, activates it, and issues a fresh central_token.
     *
     * @param array<string, mixed> $req
     * @return array{shop_id: string, central_token: string}
     */
    public static function registerShop(PDO $pdo, array $req): array
    {
        $shopName = trim((string) ($req['shop_name'] ?? ''));
        $gstin = strtoupper(trim((string) ($req['gstin'] ?? '')));
        $ownerPhone = trim((string) ($req['owner_phone'] ?? ''));

        if ($shopName === '' || $gstin === '') {
            throw new AppException('invalid_registration', 'shop_name and gstin are required', 422);
        }

        return Database::runTransaction($pdo, static function (PDO $tx) use ($shopName, $gstin, $ownerPhone): array {
            $stmt = $tx->prepare('SELECT shop_id, status FROM shops WHERE gstin = ? FOR UPDATE');
            $stmt->execute([$gstin]);
            $shop = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($shop)) {
                throw new AppException('shop_not_found', "No provisioned shop found for GSTIN {$gstin}", 422);
            }

            $shopId = (string) $shop['shop_id'];
            $token = Auth::issueShopToken($shopId);
            $tokenHash = Auth::hashToken($token);

            $tx->prepare(
                "UPDATE shops
                 SET name = ?, owner_phone = COALESCE(NULLIF(?, ''), owner_phone), central_token_hash = ?, status = 'active'
                 WHERE shop_id = ?"
            )->execute([$shopName, $ownerPhone, $tokenHash, $shopId]);

            return [
                'shop_id' => $shopId,
                'central_token' => $token,
            ];
        });
    }
}
