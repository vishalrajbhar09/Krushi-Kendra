<?php

declare(strict_types=1);

namespace KrushiKendra\Api;

use KrushiKendra\Http;

/**
 * Reserved 501 interface stubs for future Company Central federation.
 */
final class FutureController
{
    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function registerShop(): array
    {
        return [
            'status' => 501,
            'body' => Http::errorPayload(
                'not_implemented',
                'Company Central /api/auth/register-shop is reserved for a future federation phase.',
                false
            ) + [
                'contract' => [
                    'method' => 'POST',
                    'path' => '/api/auth/register-shop',
                    'request' => ['shop_name' => 'string', 'gstin' => 'string', 'owner_phone' => 'string'],
                    'response' => ['shop_id' => 'string', 'central_token' => 'string'],
                    'note' => 'InfinityFree standalone mode has no outbound server sync; non-browser clients are blocked by host bot challenge.',
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function syncHandshake(): array
    {
        return [
            'status' => 501,
            'body' => Http::errorPayload(
                'not_implemented',
                'Company Central /api/sync/handshake is reserved for a future federation phase.',
                false
            ) + [
                'contract' => [
                    'method' => 'POST',
                    'path' => '/api/sync/handshake',
                    'request' => ['shop_id' => 'string', 'last_event_id' => 'int', 'outbox_batch' => 'array'],
                    'response' => ['acked_event_ids' => 'int[]', 'central_cursor' => 'string'],
                    'note' => 'Standalone shop outbox_events retain (shop_id, event_id) for future idempotent merge.',
                ],
            ],
        ];
    }
}
