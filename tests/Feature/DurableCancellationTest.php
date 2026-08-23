<?php

namespace Tests\Feature;

use App\Contracts\PreparationProgressReporter;
use App\Exceptions\LeaseLostException;
use App\Exceptions\PreparationCancelledException;
use App\Models\MediaPreparation;
use App\Services\Media\DatabasePreparationProgressReporter;
use App\Services\Media\PreparationConcurrencyGate;
use App\Services\Media\PreparationStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DurableCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporter_stops_active_process_and_throws_when_cancelled(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $prep = $created['preparation'];
        $stateService->markRunning($prep, 'attempt_cancel_test');

        $lease = $concurrencyGate->acquire($prep, 'attempt_cancel_test', 60);

        $reporter = new DatabasePreparationProgressReporter(
            $prep,
            'attempt_cancel_test',
            $stateService,
            $concurrencyGate,
            $lease
        );

        // Simulate active child process
        $mockProcess = \Mockery::mock(Process::class);
        $mockProcess->shouldReceive('isRunning')->andReturn(true);
        $mockProcess->shouldReceive('stop')->with(3)->once();

        $reporter->registerProcess($mockProcess);

        // Request cancellation
        $stateService->requestCancellation($prep);

        // Expect reporter to throw PreparationCancelledException and stop process
        $this->expectException(PreparationCancelledException::class);
        $reporter->checkCancellation();
    }

    public function test_reporter_stops_active_process_and_throws_when_lease_lost(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);

        $created = $stateService->createPreparation(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'res_720',
            'youtube'
        );

        $prep = $created['preparation'];
        $stateService->markRunning($prep, 'attempt_lease_loss_test');

        $lease = $concurrencyGate->acquire($prep, 'attempt_lease_loss_test', 10);

        $reporter = new DatabasePreparationProgressReporter(
            $prep,
            'attempt_lease_loss_test',
            $stateService,
            $concurrencyGate,
            $lease
        );

        $mockProcess = \Mockery::mock(Process::class);
        $mockProcess->shouldReceive('isRunning')->andReturn(true);
        $mockProcess->shouldReceive('stop')->with(3)->once();

        $reporter->registerProcess($mockProcess);

        // Travel 15s into future so lease expires and cannot be renewed
        $this->travel(15)->seconds();

        $renewed = $reporter->renewLease();
        $this->assertFalse($renewed);

        $this->expectException(LeaseLostException::class);
        $reporter->checkCancellation();
    }
}
