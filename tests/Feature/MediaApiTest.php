<?php

namespace Tests\Feature;

use App\Services\Media\AnalysisService;
use App\Services\Media\DTOs\MediaFormatDTO;
use App\Services\Media\DTOs\MediaMetadataDTO;
use App\Services\Media\MediaService;
use App\Services\Security\SafeRedirectResolver;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Support\TestableSafeRedirectResolver;
use Tests\TestCase;

class MediaApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    public function test_process_fails_on_missing_url(): void
    {
        $response = $this->postJson('/api/media/process', []);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['url']);
    }

    public function test_process_fails_on_invalid_url(): void
    {
        $response = $this->postJson('/api/media/process', [
            'url' => 'not-a-valid-url-format'
        ]);
        $response->assertStatus(422);
    }

    public function test_process_rejects_unsupported_platform(): void
    {
        $response = $this->postJson('/api/media/process', [
            'url' => 'https://vimeo.com/123456789'
        ]);
        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'UNSUPPORTED_PLATFORM'
                ]
            ]);
    }

    public function test_unapproved_public_host_is_rejected_before_outbound_network_probe(): void
    {
        /** @var TestableSafeRedirectResolver $resolver */
        $resolver = app(SafeRedirectResolver::class);
        $resolver->probeInvocationCount = 0;

        $mockService = Mockery::mock(MediaService::class);
        $mockService->shouldReceive('extractMetadata')->never();
        $this->app->instance(MediaService::class, $mockService);

        $response = $this->postJson('/api/media/process', [
            'url' => 'https://example.com/watch?v=unapproved'
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'UNSUPPORTED_PLATFORM'
                ]
            ]);

        // Assert no outbound HTTP probe was ever performed
        $this->assertSame(0, $resolver->probeInvocationCount);
    }

    public function test_process_returns_metadata_and_analysis_capabilities(): void
    {
        $mockService = Mockery::mock(MediaService::class);
        $mockDto = new MediaMetadataDTO(
            platformSlug: 'youtube',
            platformName: 'YouTube',
            title: 'Sample Test Video',
            thumbnail: 'https://example.com/thumb.jpg',
            durationSeconds: 120,
            durationFormatted: '02:00',
            author: 'Test Creator',
            originalUrl: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            formats: [
                new MediaFormatDTO(
                    formatId: 'res_720',
                    extension: 'mp4',
                    qualityLabel: '720p HD',
                    filesize: 10485760,
                    filesizeHuman: '10.0 MB',
                    hasVideo: true,
                    hasAudio: true,
                    height: 720,
                    width: 1280
                )
            ]
        );

        $mockService->shouldReceive('extractMetadata')
            ->once()
            ->andReturn($mockDto);

        $this->app->instance(MediaService::class, $mockService);

        $response = $this->postJson('/api/media/process', [
            'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'async' => false
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'media' => [
                    'platform' => 'youtube',
                    'title' => 'Sample Test Video',
                    'duration' => 120
                ]
            ]);

        $data = $response->json();
        $this->assertArrayHasKey('analysis_id', $data);
        $this->assertArrayHasKey('selections', $data);
        $this->assertNotEmpty($data['selections']);
        $this->assertArrayHasKey('selection_id', $data['selections'][0]);
    }

    public function test_real_analysis_flow_invokes_redirect_policy_safely(): void
    {
        /** @var TestableSafeRedirectResolver $resolver */
        $resolver = app(SafeRedirectResolver::class);
        $resolver->mockRedirects = [
            'https://youtu.be/testShortlink' => 'https://www.youtube.com/watch?v=resolvedTarget',
        ];

        $mockService = Mockery::mock(MediaService::class);
        $mockDto = new MediaMetadataDTO(
            platformSlug: 'youtube',
            platformName: 'YouTube',
            title: 'Resolved Target Video',
            thumbnail: 'https://example.com/thumb.jpg',
            durationSeconds: 120,
            durationFormatted: '02:00',
            author: 'Test Creator',
            originalUrl: 'https://www.youtube.com/watch?v=resolvedTarget',
            formats: [
                new MediaFormatDTO(
                    formatId: 'res_720',
                    extension: 'mp4',
                    qualityLabel: '720p HD',
                    filesize: 10485760,
                    filesizeHuman: '10.0 MB',
                    hasVideo: true,
                    hasAudio: true,
                    height: 720,
                    width: 1280
                )
            ]
        );

        $mockService->shouldReceive('extractMetadata')
            ->once()
            ->with('https://www.youtube.com/watch?v=resolvedTarget')
            ->andReturn($mockDto);

        $this->app->instance(MediaService::class, $mockService);

        $response = $this->postJson('/api/media/process', [
            'url' => 'https://youtu.be/testShortlink',
        ]);

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertArrayHasKey('analysis_id', $data);
    }

    public function test_job_status_returns_404_for_unknown_job(): void
    {
        $response = $this->getJson('/api/media/jobs/non-existent-uuid-1234');
        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'JOB_NOT_FOUND'
                ]
            ]);
    }

    public function test_create_download_ticket_returns_async_task_with_valid_capability(): void
    {
        $analysisService = app(AnalysisService::class);
        $mockDto = new MediaMetadataDTO(
            platformSlug: 'youtube',
            platformName: 'YouTube',
            title: 'Sample Test Video',
            thumbnail: 'https://example.com/thumb.jpg',
            durationSeconds: 120,
            durationFormatted: '02:00',
            author: 'Test Creator',
            originalUrl: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            formats: [
                new MediaFormatDTO(
                    formatId: 'res_1080',
                    extension: 'mp4',
                    qualityLabel: '1080p Full HD',
                    filesize: 20971520,
                    filesizeHuman: '20.0 MB',
                    hasVideo: true,
                    hasAudio: true,
                    height: 1080,
                    width: 1920
                )
            ]
        );

        $analysis = $analysisService->createAnalysis($mockDto, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube');
        $analysisId = $analysis['analysis_id'];
        $selectionId = $analysis['selections'][0]['selection_id'];

        $mockService = Mockery::mock(MediaService::class);
        $mockService->shouldReceive('startAsyncPreparation')
            ->once()
            ->with('https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'res_1080', null)
            ->andReturn([
                'task_id' => 'prep_test12345678',
                'task_token' => 'test_token_abc123',
                'status' => 'queued',
                'stage' => 'queued',
                'percent' => 0,
                'message' => 'Preparing media download...',
            ]);

        $this->app->instance(MediaService::class, $mockService);

        $response = $this->postJson('/api/media/download-ticket', [
            'analysis_id' => $analysisId,
            'selection_id' => $selectionId,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'async' => true,
                'task_id' => 'prep_test12345678',
                'task_token' => 'test_token_abc123',
                'status' => 'queued',
                'stage' => 'queued',
            ]);
    }


    public function test_prohibited_caller_fields_are_rejected_on_download_ticket(): void
    {
        $prohibitedFields = [
            'url' => 'https://attacker.com/evil.mp4',
            'format' => 'bestvideo+bestaudio',
            'format_id' => 'res_1080',
            'quality' => '1080p',
            'sync' => true,
            'output_path' => '/tmp/pwnd',
            'ffmpeg_args' => '-c:v copy',
            'ytdlp_args' => '--exec rm',
        ];

        foreach ($prohibitedFields as $field => $value) {
            $response = $this->postJson('/api/media/download-ticket', [
                'analysis_id' => 'an_12345678901234567890123456789012',
                'selection_id' => 'sel_123456789012345678901234',
                $field => $value,
            ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors([$field]);
        }
    }

    public function test_create_download_ticket_fails_closed_for_unknown_analysis_id(): void
    {
        $response = $this->postJson('/api/media/download-ticket', [
            'analysis_id' => 'an_00000000000000000000000000000000',
            'selection_id' => 'sel_000000000000000000000000',
        ]);

        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'ANALYSIS_NOT_FOUND',
                ]
            ]);
    }

    public function test_create_download_ticket_fails_closed_for_unknown_selection_id(): void
    {
        $analysisService = app(AnalysisService::class);
        $mockDto = new MediaMetadataDTO(
            platformSlug: 'youtube',
            platformName: 'YouTube',
            title: 'Sample Test Video',
            thumbnail: 'https://example.com/thumb.jpg',
            durationSeconds: 120,
            durationFormatted: '02:00',
            author: 'Test Creator',
            originalUrl: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            formats: [
                new MediaFormatDTO(
                    formatId: 'res_720',
                    extension: 'mp4',
                    qualityLabel: '720p HD',
                    filesize: 10485760,
                    filesizeHuman: '10.0 MB',
                    hasVideo: true,
                    hasAudio: true,
                    height: 720,
                    width: 1280
                )
            ]
        );

        $analysis = $analysisService->createAnalysis($mockDto, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube');

        $response = $this->postJson('/api/media/download-ticket', [
            'analysis_id' => $analysis['analysis_id'],
            'selection_id' => 'sel_nonexistent_format_123',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'INVALID_SELECTION',
                ]
            ]);
    }

    public function test_download_direct_endpoint_is_deprecated(): void
    {
        $response = $this->get('/download/direct?url=https://www.youtube.com/watch?v=123');
        $response->assertStatus(410)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'ENDPOINT_DEPRECATED',
                ]
            ]);
    }

    public function test_followlocation_true_is_absent_from_application_download_code(): void
    {
        $processorCode = file_get_contents(app_path('Services/Media/MediaProcessor.php'));
        $this->assertStringNotContainsString('CURLOPT_FOLLOWLOCATION, true', $processorCode);
        $this->assertStringNotContainsString('CURLOPT_FOLLOWLOCATION => true', $processorCode);

        $extractorCode = file_get_contents(app_path('Services/Media/Extractors/TikTokExtractor.php'));
        $this->assertStringNotContainsString('CURLOPT_FOLLOWLOCATION, true', $extractorCode);
    }

    public function test_log_redaction_with_log_spy(): void
    {
        Log::spy();

        $mockService = Mockery::mock(MediaService::class);
        $mockService->shouldReceive('extractMetadata')
            ->andThrow(new \RuntimeException('Execution failed for https://googlevideo.com/videoplayback?expire=1724450000&sig=secretSignature123&token=secretToken456'));
        $this->app->instance(MediaService::class, $mockService);

        $response = $this->postJson('/api/media/process', [
            'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        ]);

        $response->assertStatus(500);

        Log::shouldHaveReceived('error')
            ->withArgs(function ($message, $context) {
                $contextString = json_encode($context);
                $this->assertStringNotContainsString('https://googlevideo.com', $contextString);
                $this->assertStringNotContainsString('secretSignature123', $contextString);
                $this->assertStringNotContainsString('secretToken456', $contextString);
                $this->assertStringNotContainsString('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $contextString);
                $this->assertArrayHasKey('url_hash', $context);
                return true;
            });
    }


    public function test_get_download_ticket_status_returns_task(): void
    {
        $mockService = Mockery::mock(MediaService::class);
        $mockService->shouldReceive('getTaskStatus')
            ->once()
            ->with('prep_test12345678', 'valid_task_token_123')
            ->andReturn([
                'task_id' => 'prep_test12345678',
                'status' => 'completed',
                'stage' => 'ready',
                'percent' => 100,
                'download_url' => url('/download/test-ticket-uuid'),
                'filename' => 'horizon_youtube_123456.mp4',
                'filesize' => 52428800,
                'ticket_id' => 'test-ticket-uuid',
            ]);

        $this->app->instance(MediaService::class, $mockService);

        $response = $this->getJson('/api/media/download-ticket/prep_test12345678/status', [
            'X-Preparation-Token' => 'valid_task_token_123',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'task_id' => 'prep_test12345678',
                'status' => 'completed',
                'download_url' => url('/download/test-ticket-uuid'),
                'filename' => 'horizon_youtube_123456.mp4',
                'filesize' => 52428800,
            ]);
    }

    public function test_cancel_download_ticket_cancels_task(): void
    {
        $mockService = Mockery::mock(MediaService::class);
        $mockService->shouldReceive('cancelTask')
            ->once()
            ->with('prep_test12345678', 'valid_task_token_123')
            ->andReturn(true);

        $this->app->instance(MediaService::class, $mockService);

        $response = $this->postJson('/api/media/download-ticket/prep_test12345678/cancel', [], [
            'X-Preparation-Token' => 'valid_task_token_123',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Download preparation task has been cancelled.',
            ]);
    }


    public function test_download_stream_returns_404_for_invalid_ticket(): void
    {
        $response = $this->get('/download/invalid-ticket-token-123');
        $response->assertStatus(404);
    }

    public function test_download_stream_succeeds_with_valid_ticket(): void
    {
        $tempDir = storage_path('framework/testing/test_media_api_' . uniqid());
        if (!is_dir($tempDir)) {
            \Illuminate\Support\Facades\File::makeDirectory($tempDir, 0755, true);
        }
        $testFile = $tempDir . '/test_sample_video.mp4';
        file_put_contents($testFile, 'dummy video binary content for testing stream response');

        $ticketId = 'valid-ticket-token-test-123';
        \Illuminate\Support\Facades\Cache::put("download_ticket:{$ticketId}", [
            'file_path' => $testFile,
            'filename' => 'sample_download.mp4',
            'mime' => 'video/mp4',
            'file_size' => filesize($testFile),
            'created_at' => time(),
        ], 3600);

        try {
            $response = $this->get("/download/{$ticketId}");
            $response->assertStatus(200);
            $response->assertHeader('Content-Disposition', 'attachment; filename=sample_download.mp4');
            $response->assertHeader('Content-Type', 'video/mp4');
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($tempDir);
        }
    }

    public function test_download_url_is_root_relative(): void
    {
        $ticketId = 'sample-uuid-ticket-456';
        $relativeUrl = route('media.download.stream', ['ticket' => $ticketId], false);
        $this->assertEquals("/download/{$ticketId}", $relativeUrl);
    }

    public function test_large_normalized_media_streams_successfully(): void
    {
        $tempDir = storage_path('framework/testing/test_stream_large_' . uniqid());
        if (!is_dir($tempDir)) {
            \Illuminate\Support\Facades\File::makeDirectory($tempDir, 0755, true);
        }
        $testFile = $tempDir . '/test_large_payload.mp4';
        file_put_contents($testFile, str_repeat('A', 8192));

        $ticketId = 'test-ticket-large-stream-' . uniqid();
        \Illuminate\Support\Facades\Cache::put("download_ticket:{$ticketId}", [
            'file_path' => $testFile,
            'filename' => 'Horizon_Normalized_Video.mp4',
            'mime' => 'video/mp4',
            'file_size' => filesize($testFile),
            'created_at' => time(),
        ], 3600);

        try {
            $response = $this->get("/download/{$ticketId}");
            $response->assertStatus(200);
            $response->assertHeader('Content-Disposition', 'attachment; filename=Horizon_Normalized_Video.mp4');
            $response->assertHeader('Content-Type', 'video/mp4');
            $response->assertHeader('Content-Length', (string) filesize($testFile));
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($tempDir);
        }
    }
}
