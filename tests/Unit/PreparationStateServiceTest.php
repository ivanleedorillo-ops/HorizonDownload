<?php

namespace Tests\Unit;

use App\Models\MediaPreparation;
use App\Models\MediaPreparationLease;
use App\Services\Media\PreparationConcurrencyGate;
use App\Services\Media\PreparationStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreparationStateServiceTest extends TestCase
{
    use RefreshDatabase;

    protected PreparationStateService $stateService;
    protected PreparationConcurrencyGate $concurrencyGate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stateService = app(PreparationStateService::class);
        $this->concurrencyGate = app(PreparationConcurrencyGate::class);
    }

    public function test_create_preparation_generates_cryptographic_token_and_persists_hash(): void
    {
        $result = $this->stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_1080',
            'youtube'
        );

        $this->assertArrayHasKey('preparation', $result);
        $this->assertArrayHasKey('task_id', $result);
        $this->assertArrayHasKey('task_token', $result);

        $this->assertStringStartsWith('prep_', $result['task_id']);
        $this->assertEquals(64, strlen($result['task_token']));

        $prep = $result['preparation'];
        $this->assertEquals(MediaPreparation::STATUS_QUEUED, $prep->status);
        $this->assertEquals(MediaPreparation::STAGE_QUEUED, $prep->stage);
        $this->assertEquals(hash('sha256', $result['task_token']), $prep->access_token_hash);
    }

    public function test_atomic_lease_fenced_state_updates_reject_expired_or_reclaimed_attempts(): void
    {
        $created = $this->stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );
        $prep = $created['preparation'];
        $attemptToken = 'attempt_live_lease_test';

        // 1. markRunning() fails atomically if lease was NOT acquired
        $runningWithoutLease = $this->stateService->markRunning($prep, $attemptToken);
        $this->assertFalse($runningWithoutLease, 'markRunning must fail closed if no live lease exists in SQL update.');

        // Acquire lease and mark running
        $lease = $this->concurrencyGate->acquire($prep, $attemptToken, 10);
        $this->assertNotNull($lease);

        $runningWithLease = $this->stateService->markRunning($prep, $attemptToken);
        $this->assertTrue($runningWithLease);

        // 2. While lease is live, progress is allowed
        $progressOk = $this->stateService->updateProgress($prep, $attemptToken, [
            'percent' => 40,
            'message' => 'Valid progress',
        ]);
        $this->assertTrue($progressOk);

        // 3. Travel beyond lease expiration
        $this->travel(15)->seconds();

        // 4. Progress write with expired lease must be REJECTED by correlated SQL WHERE EXISTS
        $progressExpired = $this->stateService->updateProgress($prep, $attemptToken, [
            'percent' => 60,
            'message' => 'Progress after lease expiry',
        ]);
        $this->assertFalse($progressExpired, 'updateProgress must be rejected by correlated WHERE EXISTS when lease is expired.');
        $this->assertEquals(40, MediaPreparation::where('id', $prep->id)->value('percent'));

        // 5. Completion with expired lease must be REJECTED
        $completedExpired = $this->stateService->markCompleted($prep, $attemptToken, [
            'filename' => 'video.mp4',
            'filesize' => 1000,
        ], 'ticket_expired');
        $this->assertFalse($completedExpired, 'markCompleted must be rejected when lease is expired.');

        // 6. Failure with expired lease must be REJECTED
        $failedExpired = $this->stateService->markFailed($prep, $attemptToken, 'ERR_EXP', 'Error after lease expiry');
        $this->assertFalse($failedExpired, 'markFailed must be rejected when lease is expired.');
    }

    public function test_reclaimed_stale_attempt_cannot_update_or_enter_terminal_state(): void
    {
        $created = $this->stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );
        $prep = $created['preparation'];
        $staleAttempt = 'attempt_stale_worker_1';

        // Worker 1 acquires and runs
        $this->concurrencyGate->acquire($prep, $staleAttempt, 10);
        $this->stateService->markRunning($prep, $staleAttempt);
        $this->stateService->updateProgress($prep, $staleAttempt, ['percent' => 25]);

        // Time advances, lease expires, Worker 2 reclaims lease under new attempt
        $this->travel(15)->seconds();
        $newAttempt = 'attempt_recovered_worker_2';
        $newLease = $this->concurrencyGate->acquire($prep, $newAttempt, 60);
        $this->assertNotNull($newLease);
        $this->stateService->markRunning($prep, $newAttempt);
        $this->stateService->updateProgress($prep, $newAttempt, ['percent' => 50]);

        // Stale Worker 1 attempts to write progress, complete, fail, or cancel
        $this->assertFalse($this->stateService->updateProgress($prep, $staleAttempt, ['percent' => 30]));
        $this->assertFalse($this->stateService->markCompleted($prep, $staleAttempt, ['filename' => 'stale.mp4', 'filesize' => 10], 't_stale'));
        $this->assertFalse($this->stateService->markFailed($prep, $staleAttempt, 'STALE_ERR', 'Stale error'));
        $this->assertFalse($this->stateService->markCancelled($prep, $staleAttempt));

        // Persisted state must remain owned by Worker 2 with percent=50
        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_RUNNING, $fresh->status);
        $this->assertEquals($newAttempt, $fresh->current_attempt_token);
        $this->assertEquals(50, $fresh->percent);
    }

    public function test_cancellation_fencing_matrix(): void
    {
        $created = $this->stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_1080',
            'youtube'
        );
        $prep = $created['preparation'];
        $attemptToken = 'attempt_cancel_matrix';

        $this->concurrencyGate->acquire($prep, $attemptToken, 10);
        $this->stateService->markRunning($prep, $attemptToken);

        // Case 1: Stale attempt token cannot mark cancelled
        $this->assertFalse($this->stateService->markCancelled($prep, 'wrong_stale_token'));

        // Case 2: Null attempt token cannot mark running preparation cancelled
        $this->assertFalse($this->stateService->markCancelled($prep, null));

        // Case 3: Missing cancellation request (cancel_requested_at is null) cannot mark cancelled
        $this->assertFalse($this->stateService->markCancelled($prep, $attemptToken));

        // User requests cancellation
        $this->stateService->requestCancellation($prep);
        $this->assertNotNull(MediaPreparation::find($prep->id)->cancel_requested_at);

        // Case 4: Expired lease cannot mark cancelled
        $this->travel(15)->seconds();
        $this->assertFalse($this->stateService->markCancelled($prep, $attemptToken));

        // Reacquire / renew live lease and verify valid live owner successfully marks cancelled
        $this->concurrencyGate->acquire($prep, $attemptToken, 60);
        $cancelledOk = $this->stateService->markCancelled($prep, $attemptToken);
        $this->assertTrue($cancelledOk);

        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_CANCELLED, $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);
    }

    public function test_queued_unowned_cancellation_via_request_cancellation(): void
    {
        $created = $this->stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );
        $prep = $created['preparation'];

        // Requesting cancellation on queued unowned preparation cancels immediately
        $cancelled = $this->stateService->requestCancellation($prep);
        $this->assertTrue($cancelled);

        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_CANCELLED, $fresh->status);
        $this->assertEquals(MediaPreparation::STAGE_CANCELLED, $fresh->stage);
        $this->assertNotNull($fresh->cancelled_at);
    }

    public function test_mark_waiting_for_capacity_updates_only_queued_unowned_records(): void
    {
        $created = $this->stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );
        $prep = $created['preparation'];

        // Queued unowned record can transition to waiting_capacity
        $updated = $this->stateService->markWaitingForCapacity($prep);
        $this->assertTrue($updated);

        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_QUEUED, $fresh->status);
        $this->assertEquals(MediaPreparation::STAGE_WAITING_CAPACITY, $fresh->stage);
        $this->assertNull($fresh->current_attempt_token);

        // Start worker on preparation
        $attemptToken = 'attempt_worker_capacity';
        $this->concurrencyGate->acquire($fresh, $attemptToken, 60);
        $this->stateService->markRunning($fresh, $attemptToken);
        $this->stateService->updateProgress($fresh, $attemptToken, [
            'stage' => MediaPreparation::STAGE_DOWNLOADING_VIDEO,
            'percent' => 30,
        ]);

        $runningFresh = MediaPreparation::find($prep->id);
        $versionBefore = $runningFresh->version;

        // Duplicate job hitting capacity must NOT mutate running record
        $duplicateAttempt = $this->stateService->markWaitingForCapacity($runningFresh);
        $this->assertFalse($duplicateAttempt);

        $runningAfter = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_RUNNING, $runningAfter->status);
        $this->assertEquals(MediaPreparation::STAGE_DOWNLOADING_VIDEO, $runningAfter->stage);
        $this->assertEquals(30, $runningAfter->percent);
        $this->assertEquals($versionBefore, $runningAfter->version);
    }

    public function test_all_terminal_states_are_strictly_immutable(): void
    {
        $created = $this->stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_1080',
            'youtube'
        );
        $prep = $created['preparation'];
        $attemptToken = 'attempt_terminal';

        $this->concurrencyGate->acquire($prep, $attemptToken, 60);
        $this->stateService->markRunning($prep, $attemptToken);
        $this->stateService->markCompleted($prep, $attemptToken, [
            'filename' => 'done.mp4',
            'filesize' => 2000,
        ], 'ticket_done');

        $completedFresh = MediaPreparation::find($prep->id);
        $versionCompleted = $completedFresh->version;

        // 1. Completed state cannot be mutated by failed, cancelled, or expired
        $this->assertFalse($this->stateService->markFailed($completedFresh, $attemptToken, 'LATE_ERR', 'Late error'));
        $this->assertFalse($this->stateService->markCancelled($completedFresh, $attemptToken));
        $this->assertFalse($this->stateService->markExpired($completedFresh));
        $this->assertEquals($versionCompleted, MediaPreparation::find($prep->id)->version);

        // 2. Failed state cannot be mutated by completed, cancelled, or expired
        $prep2 = $this->stateService->createPreparation('https://example.com/2', 'res_720', 'youtube')['preparation'];
        $this->concurrencyGate->acquire($prep2, 'attempt_fail', 60);
        $this->stateService->markRunning($prep2, 'attempt_fail');
        $this->stateService->markFailed($prep2, 'attempt_fail', 'FAIL_ERR', 'Initial failure');

        $failedFresh = MediaPreparation::find($prep2->id);
        $versionFailed = $failedFresh->version;

        $this->assertFalse($this->stateService->markCompleted($failedFresh, 'attempt_fail', ['filename' => 'f.mp4', 'filesize' => 10], 'ticket'));
        $this->assertFalse($this->stateService->markCancelled($failedFresh, 'attempt_fail'));
        $this->assertFalse($this->stateService->markExpired($failedFresh));
        $this->assertEquals($versionFailed, MediaPreparation::find($prep2->id)->version);

        // 3. Cancelled state cannot be mutated by completed, failed, or expired
        $prep3 = $this->stateService->createPreparation('https://example.com/3', 'res_720', 'youtube')['preparation'];
        $this->stateService->requestCancellation($prep3);

        $cancelledFresh = MediaPreparation::find($prep3->id);
        $versionCancelled = $cancelledFresh->version;

        $this->assertFalse($this->stateService->markCompleted($cancelledFresh, 'attempt_x', ['filename' => 'c.mp4', 'filesize' => 10], 'ticket'));
        $this->assertFalse($this->stateService->markFailed($cancelledFresh, 'attempt_x', 'ERR', 'Err'));
        $this->assertFalse($this->stateService->markExpired($cancelledFresh));
        $this->assertEquals($versionCancelled, MediaPreparation::find($prep3->id)->version);

        // 4. Expired state cannot be mutated by completed, failed, or cancelled
        $prep4 = $this->stateService->createPreparation('https://example.com/4', 'res_720', 'youtube')['preparation'];
        $this->stateService->markExpired($prep4);

        $expiredFresh = MediaPreparation::find($prep4->id);
        $versionExpired = $expiredFresh->version;

        $this->assertFalse($this->stateService->markCompleted($expiredFresh, 'attempt_y', ['filename' => 'e.mp4', 'filesize' => 10], 'ticket'));
        $this->assertFalse($this->stateService->markFailed($expiredFresh, 'attempt_y', 'ERR', 'Err'));
        $this->assertFalse($this->stateService->markCancelled($expiredFresh, 'attempt_y'));
        $this->assertEquals($versionExpired, MediaPreparation::find($prep4->id)->version);
    }

    public function test_finalize_cancelled_after_crash_requires_valid_reclaimed_lease_and_cancel_requested_at(): void
    {
        $created = $this->stateService->createPreparation('https://example.com/crash', 'res_720', 'youtube');
        $prep = $created['preparation'];

        // Worker 1 starts and acquires lease
        $this->concurrencyGate->acquire($prep, 'worker_1', 60);
        $this->stateService->markRunning($prep, 'worker_1');

        // User requests cancellation
        $this->stateService->requestCancellation($prep);
        $prep->refresh();
        $this->assertNotNull($prep->cancel_requested_at);

        // Worker 2 attempts recovery WITHOUT acquiring lease -> FAILS
        $this->assertFalse($this->stateService->finalizeCancelledAfterCrash($prep, 'worker_2'));

        // Worker 1's lease expires
        $this->travel(70)->seconds();

        // Worker 2 reclaims lease
        $lease = $this->concurrencyGate->acquire($prep, 'worker_2', 60);
        $this->assertNotNull($lease);

        // Now Worker 2 finalizes cancellation successfully
        $this->assertTrue($this->stateService->finalizeCancelledAfterCrash($prep, 'worker_2'));

        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_CANCELLED, $fresh->status);
        $this->assertEquals('worker_2', $fresh->current_attempt_token);

        // Stale worker 1 attempts to mutate or cancel -> FAILS
        $this->assertFalse($this->stateService->finalizeCancelledAfterCrash($prep, 'worker_1'));
    }

    public function test_mark_failed_with_null_token_does_not_fail_expired_preparation_race(): void
    {
        $created = $this->stateService->createPreparation('https://example.com/expiry_race', 'res_720', 'youtube');
        $prep = $created['preparation'];

        // Preparation expires past its TTL
        $this->travel(2)->hours();

        // Attempting to markFailed with null token (e.g. from job failed() race) on expired prep must fail
        $this->assertFalse($this->stateService->markFailed($prep, null, 'JOB_FAILED_BEFORE_START', 'Job failed'));

        // Preparation remains queued and can be transitioned to expired cleanly
        $fresh = MediaPreparation::find($prep->id);
        $this->assertNotEquals(MediaPreparation::STATUS_FAILED, $fresh->status);
    }
}

