<?php

namespace App\Jobs;

use App\Exceptions\LeaseLostException;
use App\Exceptions\MediaProcessingException;
use App\Exceptions\PreparationCancelledException;
use App\Models\MediaPreparation;
use App\Services\Media\DatabasePreparationProgressReporter;
use App\Services\Media\MediaProcessor;
use App\Services\Media\PreparationConcurrencyGate;
use App\Services\Media\PreparationStateService;
use App\Services\Security\LogSanitizer;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PrepareMediaDownloadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 0; // Unlimited attempts within retryUntil window
    public int $timeout = 1260; // 21 minutes max (strictly exceeds process timeout 1200s)

    public function __construct(
        public string $preparationPublicId
    ) {
        $this->queue = 'media';
        $this->timeout = (int) config('media.job_timeout_seconds', 1260);
    }


    /**
     * Determine the time at which the job should timeout retrying.
     */
    public function retryUntil(): DateTimeInterface
    {
        $prep = MediaPreparation::where('public_id', $this->preparationPublicId)->first();
        if ($prep && $prep->expires_at) {
            return $prep->expires_at;
        }

        return now()->addSeconds((int) config('media.preparation_ttl_seconds', 3600));
    }

    public function handle(
        PreparationStateService $stateService,
        PreparationConcurrencyGate $concurrencyGate,
        MediaProcessor $mediaProcessor
    ): void {
        $prep = MediaPreparation::where('public_id', $this->preparationPublicId)->first();
        if (!$prep) {
            return;
        }

        // 1. Expiration check
        if ($prep->isExpired()) {
            $stateService->markExpired($prep);
            return;
        }

        // 2. Terminal state immutability
        if ($prep->isTerminal()) {
            return;
        }

        // 3. Check if cancellation was requested
        if ($stateService->isCancelRequested($prep)) {
            if ($prep->status === MediaPreparation::STATUS_QUEUED && $prep->current_attempt_token === null) {
                $stateService->requestCancellation($prep);
                return;
            }

            if ($prep->status === MediaPreparation::STATUS_RUNNING) {
                // Running task with cancellation request whose former worker crashed:
                // Attempt to acquire/reclaim the expired preparation lease
                $recoveryToken = Str::random(32);
                $leaseDuration = (int) config('media.lease_duration_seconds', 60);
                $lease = $concurrencyGate->acquire($prep, $recoveryToken, $leaseDuration);

                if (!$lease) {
                    // Former worker's lease is still live: release retry job with bounded jitter
                    $this->release(random_int(3, 8));
                    return;
                }

                try {
                    $stateService->finalizeCancelledAfterCrash($prep, $recoveryToken);
                    return;
                } finally {
                    $concurrencyGate->release($recoveryToken);
                }
            }

            return;
        }

        $attemptToken = Str::random(32);
        $leaseDuration = (int) config('media.lease_duration_seconds', 60);


        // 4. Attempt to acquire atomic concurrency lease
        $lease = $concurrencyGate->acquire($prep, $attemptToken, $leaseDuration);

        if (!$lease) {
            // Capacity reached or live attempt active:
            // Only update queued unowned preparation; do NOT mutate state if already running
            if ($prep->status === MediaPreparation::STATUS_QUEUED && !$stateService->isCancelRequested($prep)) {
                $stateService->markWaitingForCapacity($prep);
            }

            // Release back to queue with jitter for subsequent retry
            $this->release(random_int(3, 8));
            return;
        }

        // 5. Transition to running with attempt fencing and live lease verification
        $started = $stateService->markRunning($prep, $attemptToken);
        if (!$started) {
            $concurrencyGate->release($attemptToken);
            $this->release(random_int(3, 8));
            return;
        }

        $reporter = new DatabasePreparationProgressReporter(
            $prep,
            $attemptToken,
            $stateService,
            $concurrencyGate,
            $lease
        );

        $artifact = null;

        try {
            $artifact = $mediaProcessor->processDownload(
                $prep->source_url,
                $prep->internal_format_id,
                $prep->platform_slug,
                $reporter
            );

            // Double check cancellation before publication
            if ($reporter->isCancelled()) {
                if (isset($artifact['file_path'])) {
                    @unlink($artifact['file_path']);
                }
                $stateService->markCancelled($prep, $attemptToken);
                return;
            }

            // 6. Safe Provisional-Publication Sequence
            // Step A: Renew and verify live lease immediately before finalization
            $renewed = $reporter->renewLease();
            if (!$renewed) {
                if (isset($artifact['file_path'])) {
                    @unlink($artifact['file_path']);
                }
                $this->release(random_int(3, 8));
                return;
            }

            // Step B: Generate unguessable ticket ID and put provisional ticket in cache
            $ticketId = Str::uuid()->toString();
            $ticketData = [
                'file_path' => $artifact['file_path'],
                'filename' => $artifact['filename'],
                'mime' => $artifact['mime'],
                'file_size' => $artifact['filesize'],
                'created_at' => now()->timestamp,
            ];

            $cached = false;
            try {
                $cached = Cache::put(
                    "download_ticket:{$ticketId}",
                    $ticketData,
                    now()->addMinutes((int) config('media.temp_file_lifetime_minutes', 60))
                );
                // In some cache drivers put() returns boolean true; ensure cached state is valid
                $cached = ($cached !== false);
            } catch (Throwable $e) {
                $cached = false;
            }

            if (!$cached) {
                if (isset($artifact['file_path'])) {
                    @unlink($artifact['file_path']);
                }
                throw new MediaProcessingException("Failed to publish download ticket to cache.");
            }

            // Step C: Perform fenced / live-lease-verified markCompleted()
            $completed = $stateService->markCompleted($prep, $attemptToken, $artifact, $ticketId);

            if (!$completed) {
                // Fenced completion failed (e.g. cancelled while caching or lease lost): remove provisional ticket and file
                Cache::forget("download_ticket:{$ticketId}");
                if (isset($artifact['file_path'])) {
                    @unlink($artifact['file_path']);
                }

                if ($stateService->isCancelRequested($prep)) {
                    $stateService->markCancelled($prep, $attemptToken);
                } else {
                    $this->release(random_int(3, 8));
                }
                return;
            }

        } catch (PreparationCancelledException $e) {
            if (isset($artifact['file_path'])) {
                @unlink($artifact['file_path']);
            }
            $stateService->markCancelled($prep, $attemptToken);
        } catch (LeaseLostException $e) {
            // Worker lost lease: clean up local partial file and release job for retry under new attempt
            if (isset($artifact['file_path'])) {
                @unlink($artifact['file_path']);
            }
            $this->release(random_int(3, 8));
            return;
        } catch (MediaProcessingException $e) {
            if (isset($artifact['file_path'])) {
                @unlink($artifact['file_path']);
            }
            $stateService->markFailed($prep, $attemptToken, 'PROCESSING_FAILED', $e->getMessage());
        } catch (Throwable $e) {
            if (isset($artifact['file_path'])) {
                @unlink($artifact['file_path']);
            }

            Log::error('PrepareMediaDownloadJob transient execution error', LogSanitizer::sanitizeContext([
                'public_id' => $this->preparationPublicId,
                'error' => $e->getMessage(),
            ]));

            if ($prep->isExpired()) {
                $stateService->markExpired($prep);
                return;
            }

            // Re-throw transient error to allow Laravel worker retry under retryUntil policy
            throw $e;
        } finally {
            $concurrencyGate->release($attemptToken);
        }
    }

    public function failed(?Throwable $e): void
    {
        $prep = MediaPreparation::where('public_id', $this->preparationPublicId)->first();
        if (!$prep || $prep->isTerminal()) {
            return;
        }

        $stateService = app(PreparationStateService::class);

        // 1. If preparation is past TTL expiration, mark expired
        if ($prep->isExpired()) {
            $stateService->markExpired($prep);
            return;
        }

        // 2. If preparation is queued and unowned (e.g. failed during dispatch or initial boot), fail closed safely
        if ($prep->status === MediaPreparation::STATUS_QUEUED && $prep->current_attempt_token === null) {
            $stateService->markFailed(
                $prep,
                null,
                'JOB_FAILED_BEFORE_START',
                'Download preparation job failed during queue processing.'
            );
        }

        // 3. If preparation is running, failed() cannot trust deserialized in-memory properties
        // and must never corrupt or fail closed against a potentially active or recovered worker attempt.
    }

}
