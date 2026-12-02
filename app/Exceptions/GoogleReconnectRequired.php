<?php

namespace App\Exceptions;

use App\Support\CustomerActionReason;
use RuntimeException;
use Throwable;

class GoogleReconnectRequired extends RuntimeException
{
    public function __construct(string $message, public readonly CustomerActionReason $reason = CustomerActionReason::GoogleReconnect, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
