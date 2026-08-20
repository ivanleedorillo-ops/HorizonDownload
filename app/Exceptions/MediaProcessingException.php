<?php

namespace App\Exceptions;

use Exception;

class MediaProcessingException extends Exception
{
    protected $message = 'An error occurred while processing or retrieving media streams.';
    protected $code = 500;
}
