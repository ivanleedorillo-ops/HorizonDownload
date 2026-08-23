<?php

namespace App\Services\Media;

use App\Contracts\PreparationProgressReporter;
use Symfony\Component\Process\Process;

class NullPreparationProgressReporter implements PreparationProgressReporter
{
    public function __construct(
        protected string $attemptToken = 'null_attempt_token'
    ) {}

    public function report(array $fields, bool $force = false): void
    {
        // No-op
    }

    public function isCancelled(): bool
    {
        return false;
    }

    public function checkCancellation(): void
    {
        // No-op
    }

    public function renewLease(): bool
    {
        return true;
    }

    public function getAttemptToken(): string
    {
        return $this->attemptToken;
    }

    public function registerProcess(Process $process): void
    {
        // No-op
    }

    public function unregisterProcess(?Process $process = null): void
    {
        // No-op
    }
}
