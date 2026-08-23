<?php

namespace App\Services\Media;

use App\Contracts\PreparationProgressReporter;
use App\Exceptions\LeaseLostException;
use App\Exceptions\PreparationCancelledException;
use App\Models\MediaPreparation;
use App\Models\MediaPreparationLease;
use Symfony\Component\Process\Process;

class DatabasePreparationProgressReporter implements PreparationProgressReporter
{
    protected ?Process $activeProcess = null;
    protected float $lastReportTime = 0.0;
    protected float $lastLeaseRenewTime = 0.0;
    protected ?string $lastStage = null;
    protected bool $leaseLost = false;

    public function __construct(
        public MediaPreparation $preparation,
        protected string $attemptToken,
        protected PreparationStateService $stateService,
        protected PreparationConcurrencyGate $concurrencyGate,
        protected ?MediaPreparationLease $lease = null,
        protected float $throttleIntervalSeconds = 0.25
    ) {
        $this->lastStage = $this->preparation->stage;
    }

    /**
     * Report progress event with updated field values under attempt fencing.
     *
     * @param array<string, mixed> $fields
     * @param bool $force Force update immediately regardless of throttling
     */
    public function report(array $fields, bool $force = false): void
    {
        $this->checkCancellation();

        $now = microtime(true);
        $stage = $fields['stage'] ?? $this->lastStage;
        $stageChanged = ($stage !== $this->lastStage);

        // Throttle updates unless forced or stage changed
        if (!$force && !$stageChanged && ($now - $this->lastReportTime) < $this->throttleIntervalSeconds) {
            return;
        }

        $this->lastReportTime = $now;
        $this->lastStage = $stage;

        $this->stateService->updateProgress($this->preparation, $this->attemptToken, $fields);
    }

    /**
     * Check if cancellation has been requested for this preparation.
     */
    public function isCancelled(): bool
    {
        return $this->stateService->isCancelRequested($this->preparation);
    }

    /**
     * Renew the active concurrency lease and verify attempt ownership.
     */
    public function renewLease(): bool
    {
        if ($this->leaseLost) {
            return false;
        }

        $leaseToken = $this->lease ? $this->lease->attempt_token : $this->attemptToken;
        $leaseDuration = (int) config('media.lease_duration_seconds', 60);

        $renewed = $this->concurrencyGate->renew($leaseToken, $leaseDuration);
        if (!$renewed) {
            $this->leaseLost = true;
            return false;
        }

        $this->lastLeaseRenewTime = microtime(true);
        return true;
    }

    /**
     * Get the fenced execution attempt token for this worker.
     */
    public function getAttemptToken(): string
    {
        return $this->attemptToken;
    }

    /**
     * Assert preparation is neither cancelled nor lease-lost, stopping active process and throwing.
     *
     * @throws PreparationCancelledException|LeaseLostException
     */
    public function checkCancellation(): void
    {
        if ($this->leaseLost) {
            $this->stopActiveProcess();
            throw new LeaseLostException();
        }

        if ($this->isCancelled()) {
            $this->stopActiveProcess();
            throw new PreparationCancelledException();
        }
    }

    /**
     * Safely stop any registered Symfony child process.
     */
    protected function stopActiveProcess(): void
    {
        if ($this->activeProcess && $this->activeProcess->isRunning()) {
            try {
                $this->activeProcess->stop(3);
            } catch (\Throwable $e) {
                // Ignore process termination errors during abort
            }
        }
    }

    /**
     * Register an active Symfony Process instance so it can be terminated if cancellation occurs.
     */
    public function registerProcess(Process $process): void
    {
        $this->activeProcess = $process;
    }

    /**
     * Unregister the active process when it completes normally.
     */
    public function unregisterProcess(?Process $process = null): void
    {
        if ($process === null || $this->activeProcess === $process) {
            $this->activeProcess = null;
        }
    }
}
