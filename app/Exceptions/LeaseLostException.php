<?php

namespace App\Exceptions;

use RuntimeException;

class LeaseLostException extends RuntimeException
{
    public function __construct(string $message = 'Concurrency lease was lost, expired, or claimed by another worker.')
    {
        parent::__construct($message);
    }
}
