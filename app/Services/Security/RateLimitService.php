<?php

namespace App\Services\Security;

use App\Exceptions\RateLimitExceededException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Http\Request;

class RateLimitService
{
    /**
     * Check and record an attempt for media processing.
     *
     * @throws RateLimitExceededException
     */
    public function hitProcessLimit(Request $request): void
    {
        $ip = $this->resolveClientIp($request);
        $maxAttempts = (int) config('media.rate_limits.process', 10);
        $key = 'rate_limit:process:' . hash('sha256', $ip);

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);
            throw new RateLimitExceededException("Too many processing requests. Please wait {$seconds} seconds before trying again.");
        }

        RateLimiter::hit($key, 60); // 1 minute decay
    }

    /**
     * Check and record an attempt for media download.
     *
     * @throws RateLimitExceededException
     */
    public function hitDownloadLimit(Request $request): void
    {
        $ip = $this->resolveClientIp($request);
        $maxAttempts = (int) config('media.rate_limits.download', 20);
        $key = 'rate_limit:download:' . hash('sha256', $ip);

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);
            throw new RateLimitExceededException("Too many download requests. Please wait {$seconds} seconds before trying again.");
        }

        RateLimiter::hit($key, 60);
    }

    /**
     * Securely resolve client IP.
     */
    public function resolveClientIp(Request $request): string
    {
        return $request->ip() ?: '127.0.0.1';
    }
}
