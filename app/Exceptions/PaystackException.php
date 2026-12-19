<?php

namespace App\Exceptions;

use RuntimeException;

// Paystack could not be reached, or answered with an error
class PaystackException extends RuntimeException
{
}
