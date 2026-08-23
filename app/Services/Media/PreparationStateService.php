<?php

namespace App\Services\Media;

use App\Models\MediaPreparation;
use App\Services\Security\LogSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PreparationStateService
{
    /**
     * Create a new durable media preparation record with cryptographic bearer token.
     *
     * @return array{preparation: MediaPreparation, task_id: string, task_token: string}
     */
    public function createPreparation(
        string $sourceUrl,
        string $formatId,
        string $platformSlug,
        ?int $userId = null
    ): array {
        $publicId = 'prep_' . Str::random(32);
        $taskToken = Str::random(64); // 256+ bits of cryptographic entropy
        $tokenHash = hash('sha256', $taskToken);
        $ttlSeconds = (int) config('media.preparation_ttl_seconds', 3600);
        $now = now();

        $prep = MediaPreparation::create([
            'public_id' => $publicId,
            'access_token_hash' => $tokenHash,
            'current_attempt_token' => null,
            'user_id' => $userId,
            'source_url' => $sourceUrl,
            'platform_slug' => $platformSlug,
            'internal_format_id' => $formatId,
            'status' => MediaPreparation::STATUS_QUEUED,
            'stage' => MediaPreparation::STAGE_QUEUED,
            'percent' => 0,
            'message' => 'Queued for media preparation...',
            'attempt_count' => 0,
            'version' => 1,
            'queued_at' => $now,
            'expires_at' => $now->copy()->addSeconds($ttlSeconds),
        ]);

        return [
            'preparation' => $prep,
            'task_id' => $publicId,
            'task_token' => $taskToken,
        ];
    }

    /**
     * Atomically transition a queued or recovering preparation to running with attempt fencing
     * and live lease verification embedded in the single SQL update.
     */
    public function markRunning(MediaPreparation $prep, string $attemptToken): bool
    {
        $now = now();

        $updated = MediaPreparation::where('id', $prep->id)
            ->whereIn('status', [
                MediaPreparation::STATUS_QUEUED,
                MediaPreparation::STATUS_RUNNING,
            ])
            ->whereNull('cancel_requested_at')
            ->where('expires_at', '>', $now)
            ->whereExists(function ($sub) use ($attemptToken, $now) {
                $sub->select(DB::raw(1))
                    ->from('media_preparation_leases')
                    ->whereColumn('media_preparation_leases.preparation_id', 'media_preparations.id')
                    ->where('media_preparation_leases.attempt_token', $attemptToken)
                    ->where('media_preparation_leases.expires_at', '>', $now);
            })
            ->update([
                'status' => MediaPreparation::STATUS_RUNNING,
                'stage' => MediaPreparation::STAGE_INITIALIZING,
                'current_attempt_token' => $attemptToken,
                'started_at' => $now,
                'last_progress_at' => $now,
                'attempt_count' => DB::raw('attempt_count + 1'),
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);

        if ($updated > 0) {
            $prep->refresh();
            return true;
        }

        return false;
    }

    /**
     * Update individual progress fields with attempt-fencing, live lease assertion in SQL,
     * monotonic percent, and message sanitization.
     *
     * @param array<string, mixed> $fields
     */
    public function updateProgress(MediaPreparation $prep, string $attemptToken, array $fields): bool
    {
        $now = now();
        $updates = [];

        if (isset($fields['percent'])) {
            $newPercent = max(0, min(100, (int) $fields['percent']));
            // Monotonic SQL expression preventing regression across stale in-memory instances
            $updates['percent'] = DB::raw("CASE WHEN percent < {$newPercent} THEN {$newPercent} ELSE percent END");
        }

        $allowedDirectFields = [
            'stage',
            'message',
            'downloaded_bytes',
            'total_bytes',
            'speed_bytes_per_second',
            'eta_seconds',
        ];

        foreach ($allowedDirectFields as $field) {
            if (array_key_exists($field, $fields)) {
                $val = $fields[$field];
                if ($field === 'message' && is_string($val)) {
                    $val = LogSanitizer::sanitizeMessage($val);
                }
                $updates[$field] = $val;
            }
        }

        $updates['last_progress_at'] = $now;
        $updates['updated_at'] = $now;

        $updated = MediaPreparation::where('id', $prep->id)
            ->where('current_attempt_token', $attemptToken)
            ->whereIn('status', [
                MediaPreparation::STATUS_QUEUED,
                MediaPreparation::STATUS_RUNNING,
            ])
            ->whereNull('cancel_requested_at')
            ->where('expires_at', '>', $now)
            ->whereExists(function ($sub) use ($attemptToken, $now) {
                $sub->select(DB::raw(1))
                    ->from('media_preparation_leases')
                    ->whereColumn('media_preparation_leases.preparation_id', 'media_preparations.id')
                    ->where('media_preparation_leases.attempt_token', $attemptToken)
                    ->where('media_preparation_leases.expires_at', '>', $now);
            })
            ->update($updates);

        if ($updated > 0) {
            $prep->refresh();
            return true;
        }

        return false;
    }

    /**
     * Dedicated state transition for a queued preparation waiting for concurrency capacity.
     * May update ONLY a queued, unowned, unexpired preparation without mutating or impersonating any attempt token.
     */
    public function markWaitingForCapacity(MediaPreparation $prep): bool
    {
        $now = now();

        $updated = MediaPreparation::where('id', $prep->id)
            ->where('status', MediaPreparation::STATUS_QUEUED)
            ->whereNull('current_attempt_token')
            ->whereNull('cancel_requested_at')
            ->where('expires_at', '>', $now)
            ->update([
                'stage' => MediaPreparation::STAGE_WAITING_CAPACITY,
                'message' => 'Waiting for processing capacity...',
                'updated_at' => $now,
            ]);

        if ($updated > 0) {
            $prep->refresh();
            return true;
        }

        return false;
    }

    /**
     * Atomically mark preparation completed with attempt fencing, live lease verification in SQL,
     * and publication details.
     *
     * @param array<string, mixed> $artifactData
     */
    public function markCompleted(
        MediaPreparation $prep,
        string $attemptToken,
        array $artifactData,
        ?string $ticketId = null
    ): bool {
        $now = now();

        $updated = MediaPreparation::where('id', $prep->id)
            ->where('current_attempt_token', $attemptToken)
            ->where('status', MediaPreparation::STATUS_RUNNING)
            ->whereNull('cancel_requested_at')
            ->where('expires_at', '>', $now)
            ->whereExists(function ($sub) use ($attemptToken, $now) {
                $sub->select(DB::raw(1))
                    ->from('media_preparation_leases')
                    ->whereColumn('media_preparation_leases.preparation_id', 'media_preparations.id')
                    ->where('media_preparation_leases.attempt_token', $attemptToken)
                    ->where('media_preparation_leases.expires_at', '>', $now);
            })
            ->update([
                'status' => MediaPreparation::STATUS_COMPLETED,
                'stage' => MediaPreparation::STAGE_READY,
                'percent' => 100,
                'message' => 'Your download is ready!',
                'download_ticket_id' => $ticketId,
                'output_filename' => $artifactData['filename'] ?? null,
                'output_filesize' => $artifactData['filesize'] ?? null,
                'completed_at' => $now,
                'last_progress_at' => $now,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);

        if ($updated > 0) {
            $prep->refresh();
            return true;
        }

        return false;
    }

    /**
     * Atomically mark preparation failed with user-safe sanitized error information, attempt fencing,
     * and live lease verification in SQL.
     */
    public function markFailed(
        MediaPreparation $prep,
        ?string $attemptToken,
        string $errorCode,
        string $errorMessage
    ): bool {
        $now = now();
        $sanitizedMessage = LogSanitizer::sanitizeMessage($errorMessage);

        $query = MediaPreparation::where('id', $prep->id)
            ->whereNotIn('status', [
                MediaPreparation::STATUS_COMPLETED,
                MediaPreparation::STATUS_CANCELLED,
                MediaPreparation::STATUS_EXPIRED,
                MediaPreparation::STATUS_FAILED,
            ])
            ->whereNull('cancel_requested_at'); // Cancellation wins over failure

        if ($attemptToken !== null) {
            $query->where('current_attempt_token', $attemptToken)
                ->whereExists(function ($sub) use ($attemptToken, $now) {
                    $sub->select(DB::raw(1))
                        ->from('media_preparation_leases')
                        ->whereColumn('media_preparation_leases.preparation_id', 'media_preparations.id')
                        ->where('media_preparation_leases.attempt_token', $attemptToken)
                        ->where('media_preparation_leases.expires_at', '>', $now);
                });
        } else {
            // Null attempt token may ONLY fail an unowned queued preparation that has not expired
            $query->where('status', MediaPreparation::STATUS_QUEUED)
                  ->whereNull('current_attempt_token')
                  ->where('expires_at', '>', $now);
        }

        $updated = $query->update([
            'status' => MediaPreparation::STATUS_FAILED,
            'stage' => MediaPreparation::STAGE_FAILED,
            'error_code' => $errorCode,
            'error_message' => $sanitizedMessage,
            'message' => $sanitizedMessage,
            'failed_at' => $now,
            'version' => DB::raw('version + 1'),
            'updated_at' => $now,
        ]);

        if ($updated > 0) {
            $prep->refresh();
            return true;
        }

        return false;
    }

    /**
     * Request cancellation of a preparation task.
     * Queued & unowned: cancels immediately.
     * Running: sets cancel_requested_at.
     * Terminal: idempotent no-op.
     */
    public function requestCancellation(MediaPreparation $prep): bool
    {
        $now = now();

        // 1. If queued and unowned, immediately mark cancelled
        $cancelledQueued = MediaPreparation::where('id', $prep->id)
            ->where('status', MediaPreparation::STATUS_QUEUED)
            ->whereNull('current_attempt_token')
            ->update([
                'status' => MediaPreparation::STATUS_CANCELLED,
                'stage' => MediaPreparation::STAGE_CANCELLED,
                'message' => 'Download preparation was cancelled.',
                'cancel_requested_at' => $now,
                'cancelled_at' => $now,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);

        if ($cancelledQueued > 0) {
            $prep->refresh();
            return true;
        }

        // 2. If running, flag cancel_requested_at
        $requestedRunning = MediaPreparation::where('id', $prep->id)
            ->where('status', MediaPreparation::STATUS_RUNNING)
            ->whereNull('cancel_requested_at')
            ->update([
                'cancel_requested_at' => $now,
                'message' => 'Cancelling download preparation...',
                'updated_at' => $now,
            ]);

        if ($requestedRunning > 0) {
            $prep->refresh();
            return true;
        }

        return true;
    }

    /**
     * Finalize cancellation recovery after a worker crash.
     * Requires that the running preparation has cancel_requested_at set,
     * and the retrying queue worker has acquired/reclaimed the lease with $newAttemptToken.
     */
    public function finalizeCancelledAfterCrash(MediaPreparation $prep, string $newAttemptToken): bool
    {
        $now = now();

        $updated = MediaPreparation::where('id', $prep->id)
            ->where('status', MediaPreparation::STATUS_RUNNING)
            ->whereNotNull('cancel_requested_at')
            ->whereExists(function ($sub) use ($newAttemptToken, $now) {
                $sub->select(DB::raw(1))
                    ->from('media_preparation_leases')
                    ->whereColumn('media_preparation_leases.preparation_id', 'media_preparations.id')
                    ->where('media_preparation_leases.attempt_token', $newAttemptToken)
                    ->where('media_preparation_leases.expires_at', '>', $now);
            })
            ->update([
                'status' => MediaPreparation::STATUS_CANCELLED,
                'stage' => MediaPreparation::STAGE_CANCELLED,
                'current_attempt_token' => $newAttemptToken,
                'message' => 'Download preparation was cancelled.',
                'cancelled_at' => $now,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);

        if ($updated > 0) {
            $prep->refresh();
            return true;
        }

        return false;
    }


    /**
     * Mark a running preparation cancelled after observing cancellation request.
     * Strictly requires valid attempt ownership, live lease in SQL, and non-null cancel_requested_at.
     * All terminal states are strictly immutable.
     */
    public function markCancelled(MediaPreparation $prep, ?string $attemptToken = null): bool
    {
        $now = now();

        if ($attemptToken === null) {
            return false;
        }

        $query = MediaPreparation::where('id', $prep->id)
            ->where('current_attempt_token', $attemptToken)
            ->whereNotNull('cancel_requested_at')
            ->whereNotIn('status', [
                MediaPreparation::STATUS_COMPLETED,
                MediaPreparation::STATUS_FAILED,
                MediaPreparation::STATUS_CANCELLED,
                MediaPreparation::STATUS_EXPIRED,
            ])
            ->whereExists(function ($sub) use ($attemptToken, $now) {
                $sub->select(DB::raw(1))
                    ->from('media_preparation_leases')
                    ->whereColumn('media_preparation_leases.preparation_id', 'media_preparations.id')
                    ->where('media_preparation_leases.attempt_token', $attemptToken)
                    ->where('media_preparation_leases.expires_at', '>', $now);
            });

        $updated = $query->update([
            'status' => MediaPreparation::STATUS_CANCELLED,
            'stage' => MediaPreparation::STAGE_CANCELLED,
            'message' => 'Download preparation was cancelled.',
            'cancelled_at' => $now,
            'version' => DB::raw('version + 1'),
            'updated_at' => $now,
        ]);

        if ($updated > 0) {
            $prep->refresh();
            return true;
        }

        return false;
    }

    /**
     * Mark preparation record expired.
     * All terminal states are strictly immutable.
     */
    public function markExpired(MediaPreparation $prep): bool
    {
        $now = now();

        $updated = MediaPreparation::where('id', $prep->id)
            ->whereNotIn('status', [
                MediaPreparation::STATUS_COMPLETED,
                MediaPreparation::STATUS_FAILED,
                MediaPreparation::STATUS_CANCELLED,
                MediaPreparation::STATUS_EXPIRED,
            ])
            ->update([
                'status' => MediaPreparation::STATUS_EXPIRED,
                'stage' => MediaPreparation::STAGE_EXPIRED,
                'message' => 'The download preparation task has expired.',
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);

        if ($updated > 0) {
            $prep->refresh();
            return true;
        }

        return false;
    }

    /**
     * Check if cancellation has been requested for this preparation record.
     */
    public function isCancelRequested(MediaPreparation $prep): bool
    {
        $fresh = MediaPreparation::where('id', $prep->id)
            ->select(['status', 'cancel_requested_at'])
            ->first();

        if (!$fresh) {
            return false;
        }

        return $fresh->status === MediaPreparation::STATUS_CANCELLED || $fresh->cancel_requested_at !== null;
    }

    /**
     * Verify capability authorization for a given public ID and bearer token.
     * Enforces TTL expiration (returns null if expired).
     */
    public function findAuthorized(string $publicId, ?string $rawToken): ?MediaPreparation
    {
        if (empty($publicId) || empty($rawToken)) {
            return null;
        }

        $tokenHash = hash('sha256', $rawToken);

        $prep = MediaPreparation::where('public_id', $publicId)->first();
        if (!$prep) {
            return null;
        }

        // Timing-safe comparison of the access token hash
        if (!hash_equals($prep->access_token_hash, $tokenHash)) {
            return null;
        }

        // Enforce expiration: mark expired and fail closed with 404
        if ($prep->expires_at !== null && $prep->expires_at->isPast()) {
            $this->markExpired($prep);
            return null;
        }

        if ($prep->status === MediaPreparation::STATUS_EXPIRED) {
            return null;
        }

        return $prep;
    }
}
