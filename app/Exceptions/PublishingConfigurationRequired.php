<?php

namespace App\Exceptions;

use App\Support\CustomerActionReason;
use RuntimeException;

class PublishingConfigurationRequired extends RuntimeException
{
    public function __construct(string $message, public readonly CustomerActionReason $reason = CustomerActionReason::PublishingDestination)
    {
        parent::__construct($message);
    }
}
