<?php

namespace App\Exceptions;

use Exception;

class MediaUnavailableException extends Exception
{
    protected $message = 'The requested media is unavailable, private, or cannot be accessed.';
    protected $code = 404;
}
