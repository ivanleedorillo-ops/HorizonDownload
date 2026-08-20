<?php

namespace App\Exceptions;

use Exception;

class RateLimitExceededException extends Exception
{
    protected $message = 'Too many requests. Please slow down and try again shortly.';
    protected $code = 429;
}
