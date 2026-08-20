<?php

namespace App\Exceptions;

use Exception;

class UnsupportedPlatformException extends Exception
{
    protected $message = 'The provided URL is from an unsupported or invalid platform.';
    protected $code = 422;
}
