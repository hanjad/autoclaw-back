<?php

namespace App\Exceptions;

use RuntimeException;

// Paystack could not be reached, or answered with an error
class PaystackException extends RuntimeException
{
    public function __construct(string $message, int $code = 0, ?\Throwable $previous = null, public readonly bool $uncertain = false)
    {
        parent::__construct($message, $code, $previous);
    }
}
