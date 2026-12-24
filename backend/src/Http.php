<?php

declare(strict_types=1);

namespace KrushiKendra;

/**
 * JSON response, uniform error envelope, and cursor pagination utilities.
 */
final class Http
{
    public static function requestId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function json(int $status, array $payload): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    /**
     * @return array{error: array{code: string, message: string, request_id: string, retryable: bool}}
     */
    public static function errorPayload(
        string $code,
        string $message,
        bool $retryable = false,
        ?string $requestId = null,
    ): array {
        return [
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => $requestId ?? self::requestId(),
                'retryable' => $retryable,
            ],
        ];
    }

    public static function error(
        string $code,
        string $message,
        int $status = 400,
        bool $retryable = false,
        ?string $requestId = null,
    ): never {
        self::json($status, self::errorPayload($code, $message, $retryable, $requestId));
    }

    /**
     * @return array<string, mixed>
     */
    public static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new AppException('invalid_json', 'Request body must be valid JSON', 400);
        }
        if (!is_array($decoded)) {
            throw new AppException('invalid_json', 'JSON root must be an object or array', 400);
        }
        return $decoded;
    }

    /**
     * @return array<string, string>
     */
    public static function requestHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', '-', substr($key, 5));
                $headers[strtolower($name)] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        return $headers;
    }

    /**
     * Builds keyset cursor envelope from rows fetched with LIMIT ($limit + 1).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public static function cursor(array $rows, int $limit, string $idColumn): array
    {
        $limit = max(1, min(100, $limit));
        $hasMore = count($rows) > $limit;
        $items = array_slice($rows, 0, $limit);
        $nextCursor = null;

        if ($hasMore && $items !== []) {
            $last = $items[count($items) - 1];
            $nextCursor = base64_encode((string) ($last[$idColumn] ?? ''));
        }

        return [
            'items' => $items,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    public static function requireIdempotencyKey(array $headers): string
    {
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === 'idempotency-key' && trim((string) $v) !== '') {
                return trim((string) $v);
            }
        }
        throw new AppException('idempotency_key_required', 'Idempotency-Key header is required', 400);
    }
}
