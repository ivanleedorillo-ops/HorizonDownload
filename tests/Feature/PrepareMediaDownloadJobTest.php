<?php

namespace Tests\Feature;

use App\Exceptions\LeaseLostException;
use App\Exceptions\MediaProcessingException;
use App\Jobs\PrepareMediaDownloadJob;
use App\Models\MediaPreparation;
use App\Models\MediaPreparationLease;
use App\Services\Media\MediaProcessor;
use App\Services\Media\PreparationConcurrencyGate;
use App\Services\Media\PreparationStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class PrepareMediaDownloadJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_payload_contains_only_public_preparation_id(): void
    {
        $job = new PrepareMediaDownloadJob('prep_test_public_123');
        $serialized = serialize($job);

        $this->assertStringContainsString('prep_test_public_123', $serialized);
        $this->assertStringNotContainsString('https://', $serialized);
        $this->assertStringNotContainsString('secret', $serialized);
        $this->assertStringNotContainsString('token', $serialized);
    }

    public function test_prepare_media_download_job_executes_and_publishes_ticket(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];

        $dummyFilePath = storage_path('app/temp_media/test_job_video.mp4');
        @mkdir(dirname($dummyFilePath), 0777, true);
        file_put_contents($dummyFilePath, 'dummy video content');

        $mockProcessor = Mockery::mock(MediaProcessor::class);
        $mockProcessor->shouldReceive('processDownload')
            ->once()
            ->andReturn([
                'file_path' => $dummyFilePath,
                'filename' => 'horizon_video.mp4',
                'filesize' => 20480000,
                'mime' => 'video/mp4',
            ]);

        $this->app->instance(MediaProcessor::class, $mockProcessor);

        $job = new PrepareMediaDownloadJob($publicId);
        $job->handle($stateService, $concurrencyGate, $mockProcessor);

        $prep = MediaPreparation::where('public_id', $publicId)->first();
        $this->assertEquals(MediaPreparation::STATUS_COMPLETED, $prep->status);
        $this->assertEquals(MediaPreparation::STAGE_READY, $prep->stage);
        $this->assertNotNull($prep->download_ticket_id);

        // Verify ticket is published in Cache
        $ticket = Cache::get("download_ticket:{$prep->download_ticket_id}");
        $this->assertNotNull($ticket);
        $this->assertEquals($dummyFilePath, $ticket['file_path']);

        @unlink($dummyFilePath);
    }

    public function test_cache_publication_failure_deletes_file_and_avoids_completed_status(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];

        $dummyFilePath = storage_path('app/temp_media/test_cache_fail_video.mp4');
        @mkdir(dirname($dummyFilePath), 0777, true);
        file_put_contents($dummyFilePath, 'dummy video content');

        $mockProcessor = Mockery::mock(MediaProcessor::class);
        $mockProcessor->shouldReceive('processDownload')
            ->once()
            ->andReturn([
                'file_path' => $dummyFilePath,
                'filename' => 'horizon_video.mp4',
                'filesize' => 20480000,
                'mime' => 'video/mp4',
            ]);

        $this->app->instance(MediaProcessor::class, $mockProcessor);

        // Mock Cache to return false on put
        Cache::shouldReceive('put')->andReturn(false);

        $job = new PrepareMediaDownloadJob($publicId);
        $job->handle($stateService, $concurrencyGate, $mockProcessor);

        $fresh = MediaPreparation::where('public_id', $publicId)->first();
        $this->assertEquals(MediaPreparation::STATUS_FAILED, $fresh->status);
        $this->assertNull($fresh->download_ticket_id);
        $this->assertFileDoesNotExist($dummyFilePath);
    }

    public function test_provisional_publication_race_cancellation_after_cache_put_cleans_up(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];
        $prep = $created['preparation'];

        $dummyFilePath = storage_path('app/temp_media/test_race_cancel_video.mp4');
        @mkdir(dirname($dummyFilePath), 0777, true);
        file_put_contents($dummyFilePath, 'dummy video content');

        $publishedTicketId = null;

        // Custom Spy/Wrapper for Cache::put to confirm cache write and simulate race condition
        $cacheStore = [];
        Cache::shouldReceive('put')
            ->andReturnUsing(function ($key, $val, $ttl) use (&$cacheStore, &$publishedTicketId, $stateService, $prep) {
                $cacheStore[$key] = $val;
                $publishedTicketId = str_replace('download_ticket:', '', $key);

                // Simulate race: User requests cancellation immediately after Cache::put() but before markCompleted()
                $stateService->requestCancellation($prep);
                return true;
            });

        Cache::shouldReceive('forget')
            ->andReturnUsing(function ($key) use (&$cacheStore) {
                unset($cacheStore[$key]);
                return true;
            });

        $mockProcessor = Mockery::mock(MediaProcessor::class);
        $mockProcessor->shouldReceive('processDownload')
            ->once()
            ->andReturn([
                'file_path' => $dummyFilePath,
                'filename' => 'horizon_video.mp4',
                'filesize' => 20480000,
                'mime' => 'video/mp4',
            ]);

        $this->app->instance(MediaProcessor::class, $mockProcessor);

        $job = new PrepareMediaDownloadJob($publicId);
        $job->handle($stateService, $concurrencyGate, $mockProcessor);

        $fresh = MediaPreparation::where('public_id', $publicId)->first();
        $this->assertEquals(MediaPreparation::STATUS_CANCELLED, $fresh->status);
        $this->assertNull($fresh->download_ticket_id);

        // Assert provisional cache entry was deleted and artifact file was unlinked
        $this->assertNotNull($publishedTicketId);
        $this->assertArrayNotHasKey("download_ticket:{$publishedTicketId}", $cacheStore);
        $this->assertFileDoesNotExist($dummyFilePath);
    }

    public function test_provisional_publication_race_lease_loss_after_cache_put_cleans_up(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];
        $prep = $created['preparation'];

        $dummyFilePath = storage_path('app/temp_media/test_race_lease_video.mp4');
        @mkdir(dirname($dummyFilePath), 0777, true);
        file_put_contents($dummyFilePath, 'dummy video content');

        $publishedTicketId = null;
        $cacheStore = [];

        Cache::shouldReceive('put')
            ->andReturnUsing(function ($key, $val, $ttl) use (&$cacheStore, &$publishedTicketId, $prep) {
                $cacheStore[$key] = $val;
                $publishedTicketId = str_replace('download_ticket:', '', $key);

                // Simulate race: Lease expires and is deleted before markCompleted() executes
                MediaPreparationLease::where('preparation_id', $prep->id)->delete();
                return true;
            });

        Cache::shouldReceive('forget')
            ->andReturnUsing(function ($key) use (&$cacheStore) {
                unset($cacheStore[$key]);
                return true;
            });

        $mockProcessor = Mockery::mock(MediaProcessor::class);
        $mockProcessor->shouldReceive('processDownload')
            ->once()
            ->andReturn([
                'file_path' => $dummyFilePath,
                'filename' => 'horizon_video.mp4',
                'filesize' => 20480000,
                'mime' => 'video/mp4',
            ]);

        $this->app->instance(MediaProcessor::class, $mockProcessor);

        $job = Mockery::mock(PrepareMediaDownloadJob::class, [$publicId])->makePartial();
        $job->shouldReceive('release')->once();

        $job->handle($stateService, $concurrencyGate, $mockProcessor);

        $fresh = MediaPreparation::where('public_id', $publicId)->first();
        $this->assertNotEquals(MediaPreparation::STATUS_COMPLETED, $fresh->status);
        $this->assertNull($fresh->download_ticket_id);

        // Assert provisional ticket removed and artifact deleted
        $this->assertNotNull($publishedTicketId);
        $this->assertArrayNotHasKey("download_ticket:{$publishedTicketId}", $cacheStore);
        $this->assertFileDoesNotExist($dummyFilePath);
    }


    public function test_worker_lease_loss_releases_job_for_retry(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];

        $dummyFilePath = storage_path('app/temp_media/test_lease_lost_video.mp4');
        @mkdir(dirname($dummyFilePath), 0777, true);
        file_put_contents($dummyFilePath, 'dummy video content');

        $mockProcessor = Mockery::mock(MediaProcessor::class);
        $mockProcessor->shouldReceive('processDownload')
            ->once()
            ->andReturnUsing(function () use ($dummyFilePath) {
                @unlink($dummyFilePath);
                throw new LeaseLostException();
            });

        $this->app->instance(MediaProcessor::class, $mockProcessor);

        $job = Mockery::mock(PrepareMediaDownloadJob::class, [$publicId])->makePartial();
        $job->shouldReceive('release')->once();

        $job->handle($stateService, $concurrencyGate, $mockProcessor);

        $this->assertFileDoesNotExist($dummyFilePath);
    }

    public function test_end_to_end_lease_loss_and_subsequent_retry_recovery(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];

        $dummyFilePath = storage_path('app/temp_media/test_e2e_recovery.mp4');
        @mkdir(dirname($dummyFilePath), 0777, true);
        file_put_contents($dummyFilePath, 'dummy video content');

        $callCount = 0;
        $mockProcessor = Mockery::mock(MediaProcessor::class);
        $mockProcessor->shouldReceive('processDownload')
            ->twice()
            ->andReturnUsing(function () use (&$callCount, $dummyFilePath) {
                $callCount++;
                if ($callCount === 1) {
                    throw new LeaseLostException();
                }
                return [
                    'file_path' => $dummyFilePath,
                    'filename' => 'recovered.mp4',
                    'filesize' => 5000,
                    'mime' => 'video/mp4',
                ];
            });

        $this->app->instance(MediaProcessor::class, $mockProcessor);

        $job = Mockery::mock(PrepareMediaDownloadJob::class, [$publicId])->makePartial();
        $job->shouldReceive('release')->once();

        // 1. First execution encounters LeaseLostException and calls release()
        $job->handle($stateService, $concurrencyGate, $mockProcessor);

        // Advance time beyond expired lease
        $this->travel(15)->seconds();

        // 2. Second execution (re-run of the released job) reacquires lease with new attempt and completes
        $job->handle($stateService, $concurrencyGate, $mockProcessor);

        $fresh = MediaPreparation::where('public_id', $publicId)->first();
        $this->assertEquals(MediaPreparation::STATUS_COMPLETED, $fresh->status);
        $this->assertEquals('recovered.mp4', $fresh->output_filename);

        @unlink($dummyFilePath);
    }

    public function test_failed_callback_lifecycle_does_not_corrupt_running_or_recovered_attempt(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];
        $prep = $created['preparation'];

        // Worker 2 takes over and is actively running with live lease
        $concurrencyGate->acquire($prep, 'live_worker_attempt_2', 60);
        $stateService->markRunning($prep, 'live_worker_attempt_2');

        // Stale queue worker failure arrives on deserialized job payload
        $staleJob = unserialize(serialize(new PrepareMediaDownloadJob($publicId)));
        $staleJob->failed(new \RuntimeException('Stale timeout failure'));

        // Fresh preparation must remain running under Worker 2
        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_RUNNING, $fresh->status);
        $this->assertEquals('live_worker_attempt_2', $fresh->current_attempt_token);
    }

    public function test_job_failed_on_expired_preparation_marks_expired(): void
    {
        $stateService = app(PreparationStateService::class);
        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];
        $prep = $created['preparation'];

        // Travel 2 hours into future beyond TTL
        $this->travel(2)->hours();

        $job = unserialize(serialize(new PrepareMediaDownloadJob($publicId)));
        $job->failed(new \RuntimeException('Timeout on expired prep'));

        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_EXPIRED, $fresh->status);
    }

    public function test_job_failed_on_queued_unowned_preparation_fails_closed(): void
    {
        $stateService = app(PreparationStateService::class);
        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];

        $job = unserialize(serialize(new PrepareMediaDownloadJob($publicId)));
        $job->failed(new \RuntimeException('Failed during queue worker boot'));

        $fresh = MediaPreparation::where('public_id', $publicId)->first();
        $this->assertEquals(MediaPreparation::STATUS_FAILED, $fresh->status);
        $this->assertEquals('JOB_FAILED_BEFORE_START', $fresh->error_code);
    }

    public function test_crashed_worker_cancellation_recovery_reclaims_expired_lease_and_cancels_without_invoking_processor(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];
        $prep = $created['preparation'];

        // Worker 1 starts and acquires lease
        $concurrencyGate->acquire($prep, 'worker_1', 60);
        $stateService->markRunning($prep, 'worker_1');

        // User requests cancellation while worker 1 is running
        $stateService->requestCancellation($prep);
        $prep->refresh();
        $this->assertNotNull($prep->cancel_requested_at);
        $this->assertEquals(MediaPreparation::STATUS_RUNNING, $prep->status);

        // Worker 1 crashes; time advances and lease expires
        $this->travel(70)->seconds();

        // MediaProcessor must NEVER be invoked during cancellation recovery
        $mockProcessor = Mockery::mock(MediaProcessor::class);
        $mockProcessor->shouldReceive('processDownload')->never();
        $this->app->instance(MediaProcessor::class, $mockProcessor);

        // Serialized queue retry job arrives
        $retryJob = unserialize(serialize(new PrepareMediaDownloadJob($publicId)));
        $retryJob->handle($stateService, $concurrencyGate, $mockProcessor);

        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_CANCELLED, $fresh->status);

        // Lease is cleanly released in finally block
        $activeLeases = MediaPreparationLease::where('preparation_id', $prep->id)->count();
        $this->assertEquals(0, $activeLeases);
    }

    public function test_crashed_worker_cancellation_with_still_live_lease_releases_job_with_jitter_without_mutating_ownership(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $publicId = $created['task_id'];
        $prep = $created['preparation'];

        // Worker 1 is still live
        $concurrencyGate->acquire($prep, 'live_worker_1', 60);
        $stateService->markRunning($prep, 'live_worker_1');

        // User requests cancellation
        $stateService->requestCancellation($prep);

        // Retry job arrives while worker 1 lease is still active
        $mockProcessor = Mockery::mock(MediaProcessor::class);
        $mockProcessor->shouldReceive('processDownload')->never();
        $this->app->instance(MediaProcessor::class, $mockProcessor);

        $retryJob = Mockery::mock(PrepareMediaDownloadJob::class, [$publicId])->makePartial();
        $retryJob->shouldReceive('release')->once()->with(Mockery::type('int'));

        $retryJob->handle($stateService, $concurrencyGate, $mockProcessor);

        // Ownership and running state remain unmutated under live worker 1
        $fresh = MediaPreparation::find($prep->id);
        $this->assertEquals(MediaPreparation::STATUS_RUNNING, $fresh->status);
        $this->assertEquals('live_worker_1', $fresh->current_attempt_token);
    }
}

