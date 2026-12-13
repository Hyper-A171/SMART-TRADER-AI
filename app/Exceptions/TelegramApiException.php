<?php

namespace App\Exceptions;

use RuntimeException;

class TelegramApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly bool $isRateLimited = false,
        public readonly bool $isRetryable = false,
    ) {
        parent::__construct($message);
    }
}
