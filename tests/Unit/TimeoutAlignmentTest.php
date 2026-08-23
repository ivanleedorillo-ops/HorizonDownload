<?php

namespace Tests\Unit;

use App\Exceptions\MediaDeadlineExceededException;

use App\Exceptions\MediaProcessingException;
use App\Jobs\PrepareMediaDownloadJob;
use App\Services\Media\DTOs\MediaFormatDTO;
use App\Services\Media\DTOs\MediaMetadataDTO;
use App\Services\Media\Extractors\BaseExtractor;
use App\Services\Media\Extractors\TikTokExtractor;
use App\Services\Media\MediaProcessor;
use App\Services\Media\NullPreparationProgressReporter;
use App\Services\Security\SafeRedirectResolver;
use Mockery;
use Tests\TestCase;



class TimeoutAlignmentTest extends TestCase
{
    public function test_timeout_hierarchy_is_strictly_aligned_across_configs(): void
    {
        $processTimeout = (int) config('media.process_timeout_seconds', 1200);
        $jobTimeout = (int) config('media.job_timeout_seconds', 1260);
        $databaseQueueRetryAfter = (int) config('queue.connections.database.retry_after', 1320);
        $mediaQueueRetryAfter = (int) config('media.queue_retry_after', 1320);
        $leaseDuration = (int) config('media.lease_duration_seconds', 60);

        // 1. Strict ordering: Process Timeout < Job Timeout < Database Queue Connection Retry After
        $this->assertLessThan(
            $jobTimeout,
            $processTimeout,
            'Process timeout must be strictly less than Job timeout to allow graceful worker cleanup.'
        );

        $this->assertLessThan(
            $databaseQueueRetryAfter,
            $jobTimeout,
            'Job timeout must be strictly less than database queue retry_after to prevent duplicate worker execution.'
        );

        $this->assertEquals(
            $databaseQueueRetryAfter,
            $mediaQueueRetryAfter,
            'Config media.queue_retry_after and queue.connections.database.retry_after must match.'
        );

        $this->assertLessThanOrEqual(
            60,
            $leaseDuration,
            'Lease duration should be short (<= 60s) with heartbeat renewals for prompt crash recovery.'
        );

        // 2. Validate instantiated job property and serialization timeout
        $job = new PrepareMediaDownloadJob('prep_timeout_check');
        $this->assertEquals($jobTimeout, $job->timeout);

        $serialized = serialize($job);
        $unserialized = unserialize($serialized);
        $this->assertEquals($jobTimeout, $unserialized->timeout);
    }

    public function test_processor_aborts_early_if_overall_deadline_headroom_is_insufficient(): void
    {
        $processor = app(MediaProcessor::class);
        $reporter = new NullPreparationProgressReporter();

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessage('Overall media processing deadline exceeded');

        $tempDir = storage_path('app/temp_media');
        $pastDeadline = microtime(true) + 2.0; // Only 2s remaining (< 10s headroom required)

        $processor->normalizeMediaCompatibility(
            storage_path('app/temp_media/nonexistent.mp4'),
            $reporter,
            false,
            $tempDir,
            'test_hash',
            'youtube',
            'res_720',
            $pastDeadline
        );
    }

    public function test_tiktok_download_aborts_if_overall_deadline_expires_before_metadata_extraction(): void
    {
        config(['media.process_timeout_seconds' => 5]); // 5s timeout < 10s headroom required

        $processor = app(MediaProcessor::class);
        $reporter = new NullPreparationProgressReporter();

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessage('Overall media processing deadline exceeded before TikTok metadata extraction.');

        $processor->processDownload(
            'https://www.tiktok.com/@user/video/1234567890',
            'tiktok_hd',
            'tiktok',
            $reporter
        );
    }

    public function test_tiktok_download_aborts_during_direct_curl_transfer_when_overall_deadline_reached(): void
    {
        config(['media.process_timeout_seconds' => 1200]);

        $mockExtractor = Mockery::mock(TikTokExtractor::class);
        $dummyFormat = new MediaFormatDTO(
            formatId: 'tiktok_hd',
            extension: 'mp4',
            qualityLabel: '1080p HD',
            filesize: 10485760,
            filesizeHuman: '10.0 MB',
            hasVideo: true,
            hasAudio: true,
            height: 1920,
            width: 1080,
            directUrl: 'https://v16-webapp-prime.tiktok.com/video.mp4'
        );
        $dummyMetadata = new MediaMetadataDTO(
            platformSlug: 'tiktok',
            platformName: 'TikTok',
            title: 'Test TikTok',
            thumbnail: 'https://example.com/thumb.jpg',
            durationSeconds: 15,
            durationFormatted: '0:15',
            author: 'TestUser',
            originalUrl: 'https://www.tiktok.com/@user/video/1234567890',
            formats: [$dummyFormat]
        );
        $mockExtractor->shouldReceive('extractMetadata')->andReturn($dummyMetadata);
        $this->app->instance(TikTokExtractor::class, $mockExtractor);


        $mockResolver = Mockery::mock(SafeRedirectResolver::class);
        $mockResolver->shouldReceive('downloadStreamToFile')
            ->once()
            ->andReturnUsing(function ($url, $dest, $limit, $timeout, $callback) {
                // Sleep 250ms to push microtime past overallDeadline
                usleep(250000);
                $abort = $callback(100000, 50000);
                if ($abort) {
                    throw new \RuntimeException('Aborted by progress callback');
                }
                return true;
            });
        $this->app->instance(SafeRedirectResolver::class, $mockResolver);

        $processor = new MediaProcessor($mockResolver);
        $processor->deadlineHeadroomSeconds = 0.1;
        $reporter = new NullPreparationProgressReporter();

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessage('Overall media processing deadline exceeded during TikTok download.');

        $method = new \ReflectionMethod(MediaProcessor::class, 'processTikTokDownload');
        $method->setAccessible(true);
        $method->invoke(
            $processor,
            'https://www.tiktok.com/@user/video/1234567890',
            'tiktok_hd',
            $reporter,
            microtime(true),
            microtime(true) + 0.2,
            'test_tiktok_hash'
        );
    }

    public function test_media_processor_passes_absolute_deadline_into_tiktok_extractor(): void
    {
        $expectedDeadline = microtime(true) + 500.0;

        $mockExtractor = Mockery::mock(TikTokExtractor::class);
        $dummyFormat = new MediaFormatDTO('tiktok_hd', 'mp4', '1080p', null, 'HD', true, true, 1080, 1920, 'https://v16.tiktok.com/v.mp4');
        $dummyMetadata = new MediaMetadataDTO('tiktok', 'TikTok', 'Title', null, 15, '0:15', 'Author', 'https://tiktok.com/1', [$dummyFormat]);

        $mockExtractor->shouldReceive('extractMetadata')
            ->once()
            ->with('https://www.tiktok.com/@user/video/1234567890', $expectedDeadline)
            ->andReturn($dummyMetadata);

        $this->app->instance(TikTokExtractor::class, $mockExtractor);

        $mockResolver = Mockery::mock(SafeRedirectResolver::class);
        $mockResolver->shouldReceive('downloadStreamToFile')
            ->once()
            ->andReturnUsing(function ($url, $dest) {
                @mkdir(dirname($dest), 0777, true);
                file_put_contents($dest, str_repeat('dummy video data ', 1000));
                return true;
            });
        $this->app->instance(SafeRedirectResolver::class, $mockResolver);

        $processor = Mockery::mock(MediaProcessor::class, [$mockResolver])->makePartial();
        $processor->shouldReceive('normalizeMediaCompatibility')->once()->andReturnUsing(function ($rawPath) {
            return $rawPath;
        });

        $reporter = new NullPreparationProgressReporter();

        $method = new \ReflectionMethod(MediaProcessor::class, 'processTikTokDownload');
        $method->setAccessible(true);
        $result = $method->invoke(
            $processor,
            'https://www.tiktok.com/@user/video/1234567890',
            'tiktok_hd',
            $reporter,
            microtime(true),
            $expectedDeadline,
            'test_tiktok_hash'
        );

        $this->assertIsArray($result);
        $this->assertEquals('video/mp4', $result['mime']);
    }

    public function test_tikwm_is_not_attempted_if_ytdlp_exhausts_deadline(): void
    {
        $extractor = Mockery::mock(TikTokExtractor::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $deadline = microtime(true) + 0.5;

        // Simulate yt-dlp failing after consuming the deadline budget
        $extractor->shouldReceive('executeYtDlpDump')
            ->once()
            ->andReturnUsing(function () {
                usleep(600000); // 0.6s sleep pushes time past 0.5s deadline
                throw new \RuntimeException('yt-dlp blocked');
            });

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessage('Overall media processing deadline exceeded before TikWM metadata extraction.');

        $extractor->extractMetadata('https://www.tiktok.com/@user/video/1234567890', $deadline);
    }


    public function test_media_processor_rechecks_deadline_immediately_after_metadata_extraction(): void
    {
        $mockExtractor = Mockery::mock(TikTokExtractor::class);
        $dummyFormat = new MediaFormatDTO('tiktok_hd', 'mp4', '1080p', null, 'HD', true, true, 1080, 1920, 'https://v16.tiktok.com/v.mp4');
        $dummyMetadata = new MediaMetadataDTO('tiktok', 'TikTok', 'Title', null, 15, '0:15', 'Author', 'https://tiktok.com/1', [$dummyFormat]);

        $mockExtractor->shouldReceive('extractMetadata')
            ->once()
            ->andReturnUsing(function () {
                usleep(150000); // 150ms
                return new MediaMetadataDTO('tiktok', 'TikTok', 'Title', null, 15, '0:15', 'Author', 'https://tiktok.com/1', []);
            });

        $this->app->instance(TikTokExtractor::class, $mockExtractor);

        $processor = new MediaProcessor();
        $processor->deadlineHeadroomSeconds = 0.5;
        $reporter = new NullPreparationProgressReporter();

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessage('Overall media processing deadline exceeded after TikTok metadata extraction.');

        $method = new \ReflectionMethod(MediaProcessor::class, 'processTikTokDownload');
        $method->setAccessible(true);
        $method->invoke(
            $processor,
            'https://www.tiktok.com/@user/video/1234567890',
            'tiktok_hd',
            $reporter,
            microtime(true),
            microtime(true) + 0.55, // initial headroom 0.55 > 0.5 passes initial check, but after 150ms sleep becomes 0.4 < 0.5
            'test_tiktok_hash'
        );
    }

    public function test_timeout_budgets_with_large_remaining_deadline(): void
    {
        $deadline = microtime(true) + 500.0;

        $ytdlpBudget = BaseExtractor::calculateYtDlpTimeoutBudget($deadline);
        $this->assertEquals(30, $ytdlpBudget['process_timeout']);
        $this->assertEquals(30, $ytdlpBudget['socket_timeout']);

        $tikwmBudget = TikTokExtractor::calculateTikWmTimeoutBudget($deadline);
        $this->assertEquals(10, $tikwmBudget['transfer_timeout']);
        $this->assertEquals(5, $tikwmBudget['connect_timeout']);
    }

    public function test_timeout_budgets_with_tight_remaining_deadline(): void
    {
        $deadline = microtime(true) + 4.2;

        $ytdlpBudget = BaseExtractor::calculateYtDlpTimeoutBudget($deadline);
        $this->assertLessThanOrEqual(4, $ytdlpBudget['process_timeout']);
        $this->assertLessThanOrEqual(4, $ytdlpBudget['socket_timeout']);
        $this->assertGreaterThanOrEqual(1, $ytdlpBudget['process_timeout']);

        $tikwmBudget = TikTokExtractor::calculateTikWmTimeoutBudget($deadline);
        $this->assertLessThanOrEqual(4, $tikwmBudget['transfer_timeout']);
        $this->assertLessThanOrEqual(4, $tikwmBudget['connect_timeout']);
        $this->assertGreaterThanOrEqual(1, $tikwmBudget['transfer_timeout']);
    }

    public function test_timeout_budgets_with_no_deadline_retain_default_caps(): void
    {
        $ytdlpBudget = BaseExtractor::calculateYtDlpTimeoutBudget(null);
        $this->assertEquals(30, $ytdlpBudget['process_timeout']);
        $this->assertEquals(30, $ytdlpBudget['socket_timeout']);

        $tikwmBudget = TikTokExtractor::calculateTikWmTimeoutBudget(null);
        $this->assertEquals(10, $tikwmBudget['transfer_timeout']);
        $this->assertEquals(5, $tikwmBudget['connect_timeout']);
    }

    public function test_ordinary_ytdlp_process_failure_still_invokes_tikwm_fallback_and_returns_metadata(): void
    {
        $extractor = Mockery::mock(TikTokExtractor::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $deadline = microtime(true) + 100.0;

        // yt-dlp fails with ordinary process failure
        $extractor->shouldReceive('executeYtDlpDump')
            ->once()
            ->with('https://www.tiktok.com/@user/video/1234567890', $deadline)
            ->andThrow(new MediaProcessingException('External media extractor encountered an execution error.'));

        $extractor->shouldReceive('extractViaTikWm')
            ->once()
            ->with('https://www.tiktok.com/@user/video/1234567890', $deadline)
            ->andReturn([
                'title' => 'Fallback Video Title',
                'thumbnail' => 'https://example.com/thumb.jpg',
                'duration' => 20,
                'uploader' => 'Fallback Creator',
                'hd_url' => 'https://v16.tiktok.com/hd.mp4',
                'sd_url' => 'https://v16.tiktok.com/sd.mp4',
                'audio_url' => 'https://v16.tiktok.com/audio.mp3',
                'width' => 1080,
                'height' => 1920,
            ]);

        $metadata = $extractor->extractMetadata('https://www.tiktok.com/@user/video/1234567890', $deadline);

        $this->assertInstanceOf(MediaMetadataDTO::class, $metadata);
        $this->assertEquals('Fallback Video Title', $metadata->title);
        $this->assertCount(3, $metadata->formats);
    }

    public function test_ytdlp_media_deadline_exceeded_exception_never_invokes_tikwm_fallback(): void
    {
        $extractor = Mockery::mock(TikTokExtractor::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $deadline = microtime(true) + 100.0;

        // yt-dlp throws MediaDeadlineExceededException
        $extractor->shouldReceive('executeYtDlpDump')
            ->once()
            ->with('https://www.tiktok.com/@user/video/1234567890', $deadline)
            ->andThrow(new MediaDeadlineExceededException('Overall media processing deadline exceeded during yt-dlp metadata extraction.'));

        // TikWM MUST NOT be invoked
        $extractor->shouldReceive('extractViaTikWm')->never();

        $this->expectException(MediaDeadlineExceededException::class);
        $this->expectExceptionMessage('Overall media processing deadline exceeded during yt-dlp metadata extraction.');

        $extractor->extractMetadata('https://www.tiktok.com/@user/video/1234567890', $deadline);
    }

    public function test_tikwm_curl_is_never_started_if_dns_resolution_exhausts_deadline(): void
    {
        $validator = Mockery::mock(\App\Services\Security\UrlValidator::class);
        $validator->shouldReceive('resolvePublicIpAddresses')
            ->once()
            ->with('www.tikwm.com')
            ->andReturnUsing(function () {
                usleep(400000); // 400ms sleep pushes time past 300ms deadline
                return ['104.21.31.217'];
            });

        $this->app->instance(\App\Services\Security\UrlValidator::class, $validator);

        $extractor = new TikTokExtractor();
        $deadline = microtime(true) + 0.3; // 300ms initial deadline

        $this->expectException(MediaDeadlineExceededException::class);
        $this->expectExceptionMessage('Overall media processing deadline exceeded before TikWM metadata extraction.');

        $method = new \ReflectionMethod(TikTokExtractor::class, 'extractViaTikWm');
        $method->setAccessible(true);
        $method->invoke($extractor, 'https://www.tiktok.com/@user/video/1234567890', $deadline);
    }
}





