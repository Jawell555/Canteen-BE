<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class CloudinaryException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 502,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
