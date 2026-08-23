<?php

namespace App\Services\Media;

use App\Models\MediaPreparation;
use App\Models\MediaPreparationLease;
use Illuminate\Support\Facades\DB;
use Throwable;

class PreparationConcurrencyGate
{
    /**
     * Ensure the mutex row exists and serialize access via row/write lock.
     * Works across MySQL (lockForUpdate) and SQLite (UPDATE transaction lock).
     */
    protected function lockMutex(): void
    {
        $now = now();

        DB::table('media_preparation_mutexes')->insertOrIgnore([
            'id' => 1,
            'name' => 'global_concurrency_gate',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('media_preparation_mutexes')
            ->where('id', 1)
            ->lockForUpdate()
            ->update(['updated_at' => $now]);
    }

    /**
     * Atomically attempt to acquire a concurrency lease under database mutex serialization.
     *
     * Invariants:
     * - Active, non-expired lease count never exceeds max_concurrent_downloads;
     * - A different attempt cannot steal or duplicate another live lease;
     * - Stale leases are reclaimed only when expired;
     * - Same-attempt acquisition is idempotent;
     * - Safe across SQLite tests and MySQL production with lock contention retry.
     */
    public function acquire(
        MediaPreparation $preparation,
        string $attemptToken,
        int $leaseDurationSeconds = 60,
        int $maxRetries = 3
    ): ?MediaPreparationLease {
        $attempts = 0;

        while (true) {
            try {
                return DB::transaction(function () use ($preparation, $attemptToken, $leaseDurationSeconds) {
                    $this->lockMutex();
                    $now = now();

                    // 1. Reclaim any expired leases across the system
                    MediaPreparationLease::where('expires_at', '<', $now)->delete();

                    // 2. Check existing lease for this preparation
                    $existing = MediaPreparationLease::where('preparation_id', $preparation->id)->first();
                    if ($existing) {
                        if ($existing->attempt_token === $attemptToken) {
                            // Idempotent re-acquisition by same attempt: renew expiration
                            $existing->update([
                                'heartbeat_at' => $now,
                                'expires_at' => $now->copy()->addSeconds($leaseDurationSeconds),
                            ]);
                            return $existing;
                        }

                        // If existing lease is still live and belongs to another attempt, do not steal or duplicate
                        if ($existing->expires_at >= $now) {
                            return null;
                        }

                        // Stale expired lease from previous attempt can be removed
                        $existing->delete();
                    }

                    // 3. Enforce global concurrency limit
                    $maxConcurrent = (int) config('media.max_concurrent_downloads', 3);
                    $activeCount = MediaPreparationLease::where('expires_at', '>=', $now)->count();

                    if ($activeCount >= $maxConcurrent) {
                        return null;
                    }

                    // 4. Create and return new lease
                    return MediaPreparationLease::create([
                        'preparation_id' => $preparation->id,
                        'attempt_token' => $attemptToken,
                        'worker_pid' => getmypid() ?: null,
                        'acquired_at' => $now,
                        'heartbeat_at' => $now,
                        'expires_at' => $now->copy()->addSeconds($leaseDurationSeconds),
                    ]);
                }, 5);
            } catch (Throwable $e) {
                $attempts++;
                $msg = strtolower($e->getMessage());
                $isLockError = str_contains($msg, 'locked') || str_contains($msg, 'busy') || str_contains($msg, 'deadlock');

                if ($attempts >= $maxRetries || !$isLockError) {
                    throw $e;
                }

                usleep(random_int(10000, 50000));
            }
        }
    }

    /**
     * Renew an active concurrency lease heartbeat and extend its expiration.
     * Fails closed if lease was lost, expired, or reclaimed.
     */
    public function renew(MediaPreparationLease|string $leaseOrAttemptToken, int $extendSeconds = 60): bool
    {
        $attemptToken = is_string($leaseOrAttemptToken)
            ? $leaseOrAttemptToken
            : $leaseOrAttemptToken->attempt_token;

        $now = now();

        $updated = MediaPreparationLease::where('attempt_token', $attemptToken)
            ->where('expires_at', '>=', $now)
            ->update([
                'heartbeat_at' => $now,
                'expires_at' => $now->copy()->addSeconds($extendSeconds),
            ]);

        return $updated > 0;
    }

    /**
     * Verify if a valid, unexpired concurrency lease is currently held for a preparation.
     */
    public function isLeaseActive(int $preparationId, string $attemptToken): bool
    {
        $now = now();

        return MediaPreparationLease::where('preparation_id', $preparationId)
            ->where('attempt_token', $attemptToken)
            ->where('expires_at', '>=', $now)
            ->exists();
    }

    /**
     * Release a concurrency lease with attempt ownership verification.
     * Safe to call repeatedly.
     */
    public function release(MediaPreparationLease|string|null $leaseOrAttemptToken): bool
    {
        if ($leaseOrAttemptToken === null) {
            return true;
        }

        $attemptToken = is_string($leaseOrAttemptToken)
            ? $leaseOrAttemptToken
            : $leaseOrAttemptToken->attempt_token;

        $deleted = MediaPreparationLease::where('attempt_token', $attemptToken)->delete();

        return $deleted > 0;
    }

    /**
     * Get the number of currently active, non-expired concurrency leases.
     */
    public function getActiveCount(): int
    {
        return DB::transaction(function () {
            $this->lockMutex();
            $now = now();
            MediaPreparationLease::where('expires_at', '<', $now)->delete();

            return MediaPreparationLease::where('expires_at', '>=', $now)->count();
        });
    }
}
