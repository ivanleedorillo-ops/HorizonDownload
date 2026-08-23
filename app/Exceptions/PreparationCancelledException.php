<?php

namespace App\Exceptions;

use RuntimeException;

class PreparationCancelledException extends RuntimeException
{
    public function __construct(string $message = 'Media download preparation was cancelled.')
    {
        parent::__construct($message);
    }
}
