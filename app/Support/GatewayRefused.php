<?php

namespace App\Support;

use RuntimeException;

/** The payment gateway answered, but with a non-success respCode. */
class GatewayRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $respCode = '')
    {
        parent::__construct($message);
    }
}
