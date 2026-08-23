<?php

namespace Tests\Feature;

use App\Contracts\PreparationProgressReporter;
use App\Exceptions\PreparationCancelledException;
use App\Services\Media\MediaProcessor;
use App\Services\Media\PreparationConcurrencyGate;
use App\Services\Media\PreparationStateService;
use App\Services\Security\SafeRedirectResolver;
use App\Services\Security\UrlValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\TestableUrlValidator;
use Tests\TestCase;

class SubprocessSupervisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_silent_subprocess_periodically_renews_heartbeat(): void
    {
        $stateService = app(PreparationStateService::class);
        $concurrencyGate = app(PreparationConcurrencyGate::class);
        $processor = app(MediaProcessor::class);
        $processor->heartbeatIntervalSeconds = 0.05; // 50ms test interval

        $created = $stateService->createPreparation('https://example.com/1', 'res_720', 'youtube');
        $prep = $created['preparation'];
        $lease = $concurrencyGate->acquire($prep, 'attempt_silent_hb', 60);
        $stateService->markRunning($prep, 'attempt_silent_hb');

        $mockReporter = Mockery::mock(PreparationProgressReporter::class);
        $mockReporter->shouldReceive('registerProcess')->once();
        $mockReporter->shouldReceive('unregisterProcess')->once();
        $mockReporter->shouldReceive('checkCancellation')->atLeast()->times(2);
        $mockReporter->shouldReceive('renewLease')->atLeast()->times(2)->andReturn(true);

        // Run silent synthetic process sleeping for 200ms
        $process = new Process([PHP_BINARY, '-r', 'usleep(200000);']);
        $tempDir = storage_path('app/temp_media');

        $processor->runSupervisedProcess(
            $process,
            $mockReporter,
            microtime(true) + 10.0,
            $tempDir,
            'test_silent_hash',
            function () {}
        );

        $this->assertFalse($process->isRunning());
    }

    public function test_cancellation_aborts_silent_subprocess(): void
    {
        $processor = app(MediaProcessor::class);
        $processor->heartbeatIntervalSeconds = 0.05;

        $mockReporter = Mockery::mock(PreparationProgressReporter::class);
        $mockReporter->shouldReceive('registerProcess')->once();
        $mockReporter->shouldReceive('unregisterProcess')->once();
        $mockReporter->shouldReceive('checkCancellation')->andThrow(new PreparationCancelledException());

        $process = new Process([PHP_BINARY, '-r', 'usleep(1000000);']);
        $tempDir = storage_path('app/temp_media');

        $this->expectException(PreparationCancelledException::class);

        $processor->runSupervisedProcess(
            $process,
            $mockReporter,
            microtime(true) + 10.0,
            $tempDir,
            'test_cancel_hash',
            function () {}
        );
    }

    public function test_offline_loopback_curl_progress_callback_cancellation_closes_handles_and_deletes_partial_file(): void
    {
        $port = random_int(18080, 18990);
        $serverScript = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "loopback_server_{$port}.php";
        file_put_contents($serverScript, "<?php
            header('Content-Type: video/mp4');
            header('Content-Length: 2097152');
            for (\$i = 0; \$i < 20; \$i++) {
                echo str_repeat('X', 104857);
                if (function_exists('ob_flush')) { @ob_flush(); }
                flush();
                usleep(20000);
            }
        ");

        $serverProc = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", $serverScript]);
        $serverProc->start();
        usleep(100000); // 100ms startup

        $destination = storage_path("app/temp_media/test_loopback_cancel_{$port}.mp4");
        @mkdir(dirname($destination), 0777, true);

        try {
            $urlValidator = new TestableUrlValidator();
            $urlValidator->allowLoopback = true;
            $urlValidator->customDnsMap['127.0.0.1'] = ['127.0.0.1'];
            $this->app->instance(UrlValidator::class, $urlValidator);

            $resolver = new SafeRedirectResolver($urlValidator);

            $invokedCount = 0;
            $aborted = false;

            try {
                $resolver->downloadStreamToFile(
                    "http://127.0.0.1:{$port}/video.mp4",
                    $destination,
                    null,
                    5,
                    function (int $dlTotal, int $dlNow) use (&$invokedCount) {
                        $invokedCount++;
                        if ($dlNow > 1000) {
                            return true; // Signal cURL abort
                        }
                        return false;
                    }
                );
            } catch (\Throwable $e) {
                $aborted = true;
            }

            // Assert: callback was invoked at least once, transfer aborted, partial file deleted
            $this->assertTrue($aborted, 'cURL transfer must abort when callback returns true.');
            $this->assertGreaterThan(0, $invokedCount, 'Progress callback must have been invoked.');
            $this->assertFileDoesNotExist($destination, 'Partial stream file must be unlinked after abort.');
        } finally {
            if ($serverProc->isRunning()) {
                $serverProc->stop(0);
            }
            @unlink($serverScript);
            @unlink($destination);
        }
    }

    public function test_offline_loopback_curl_callback_exception_is_safely_rethrown_and_deletes_partial_file(): void
    {
        $port = random_int(19000, 19990);
        $serverScript = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "loopback_server_exc_{$port}.php";
        file_put_contents($serverScript, "<?php
            header('Content-Type: video/mp4');
            header('Content-Length: 2097152');
            for (\$i = 0; \$i < 20; \$i++) {
                echo str_repeat('Y', 104857);
                if (function_exists('ob_flush')) { @ob_flush(); }
                flush();
                usleep(20000);
            }
        ");

        $serverProc = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", $serverScript]);
        $serverProc->start();
        usleep(100000); // 100ms startup

        $destination = storage_path("app/temp_media/test_loopback_exc_{$port}.mp4");
        @mkdir(dirname($destination), 0777, true);

        try {
            $urlValidator = new TestableUrlValidator();
            $urlValidator->allowLoopback = true;
            $urlValidator->customDnsMap['127.0.0.1'] = ['127.0.0.1'];
            $this->app->instance(UrlValidator::class, $urlValidator);

            $resolver = new SafeRedirectResolver($urlValidator);

            $invokedCount = 0;
            $caughtException = null;

            try {
                $resolver->downloadStreamToFile(
                    "http://127.0.0.1:{$port}/video.mp4",
                    $destination,
                    null,
                    5,
                    function (int $dlTotal, int $dlNow) use (&$invokedCount) {
                        $invokedCount++;
                        if ($dlNow > 1000) {
                            throw new \RuntimeException("Deliberate test callback failure.");
                        }
                        return false;
                    }
                );
            } catch (\Throwable $e) {
                $caughtException = $e;
            }

            // Assert: exception was caught and rethrown, callback invoked, partial file deleted
            $this->assertInstanceOf(\RuntimeException::class, $caughtException);
            $this->assertEquals("Deliberate test callback failure.", $caughtException->getMessage());
            $this->assertGreaterThan(0, $invokedCount);
            $this->assertFileDoesNotExist($destination, 'Partial stream file must be unlinked after exception.');
        } finally {
            if ($serverProc->isRunning()) {
                $serverProc->stop(0);
            }
            @unlink($serverScript);
            @unlink($destination);
        }
    }
}
