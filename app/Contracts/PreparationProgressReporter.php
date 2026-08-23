<?php

namespace App\Contracts;

use Symfony\Component\Process\Process;

interface PreparationProgressReporter
{
    /**
     * Report progress event with updated field values.
     *
     * @param array<string, mixed> $fields
     * @param bool $force Force update immediately regardless of throttling
     */
    public function report(array $fields, bool $force = false): void;

    /**
     * Check if cancellation has been requested for this preparation.
     */
    public function isCancelled(): bool;

    /**
     * Assert preparation is not cancelled, throwing PreparationCancelledException if cancelled.
     *
     * @throws \App\Exceptions\PreparationCancelledException
     */
    public function checkCancellation(): void;

    /**
     * Renew the active concurrency lease and verify ownership.
     *
     * @return bool True if lease remains active and owned, false if lease was lost
     */
    public function renewLease(): bool;

    /**
     * Get the fenced execution attempt token for this worker.
     */
    public function getAttemptToken(): string;

    /**
     * Register an active Symfony Process instance so it can be terminated if cancellation occurs.
     */
    public function registerProcess(Process $process): void;

    /**
     * Unregister the active process when it completes normally.
     */
    public function unregisterProcess(?Process $process = null): void;
}
