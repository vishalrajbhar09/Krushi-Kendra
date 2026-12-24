<?php

declare(strict_types=1);

namespace KrushiKendra;

use RuntimeException;
use Throwable;

/**
 * Domain/API exception mapped directly to the uniform error envelope.
 */
class AppException extends RuntimeException
{
    /** @var string */
    public $code;
    public int $status;
    public bool $retryable;

    public function __construct(
        string $code,
        string|int $message = '',
        int $status = 400,
        bool $retryable = false,
        ?Throwable $previous = null,
    ) {
        if (is_int($message)) {
            $status = $message;
            $message = $code;
        } elseif ($message === '') {
            $message = $code;
        }

        parent::__construct($message, 0, $previous);
        $this->code = $code;
        $this->status = $status;
        $this->retryable = $retryable;
    }
}
