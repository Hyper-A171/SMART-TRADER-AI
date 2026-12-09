<?php

namespace App\Exceptions;

use App\Models\PaperOrder;
use RuntimeException;

class PaperOrderRejectedException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly PaperOrder $order,
    ) {
        parent::__construct($message);
    }
}
