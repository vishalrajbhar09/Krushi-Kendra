<?php

declare(strict_types=1);

namespace KrushiKendra\Central;

use RuntimeException;
use Throwable;

/**
 * Domain/API exception mapped to Central's uniform error envelope.
 */
class AppException extends RuntimeException
{
    /** @var string */
    public $code;
    public int $status;
    public bool $retryable;

    public function __construct(
        string $code,
        string $message = '',
        int $status = 400,
        bool $retryable = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $code, 0, $previous);
        $this->code = $code;
        $this->status = $status;
        $this->retryable = $retryable;
    }
}
