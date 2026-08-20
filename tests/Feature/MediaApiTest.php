<?php

namespace Tests\Feature;

use App\Services\Media\DTOs\MediaFormatDTO;
use App\Services\Media\DTOs\MediaMetadataDTO;
use App\Services\Media\MediaService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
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

    public function test_process_returns_metadata_successfully_with_mock(): void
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

    public function test_create_download_ticket_returns_async_task(): void
    {
        $mockService = Mockery::mock(MediaService::class);
        $mockService->shouldReceive('startAsyncPreparation')
            ->once()
            ->with('https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'res_1080')
            ->andReturn([
                'task_id' => 'task_test12345678',
                'status' => 'processing',
                'message' => 'Preparing media download...',
            ]);

        $this->app->instance(MediaService::class, $mockService);

        $response = $this->postJson('/api/media/download-ticket', [
            'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'format_id' => 'res_1080',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'async' => true,
                'task_id' => 'task_test12345678',
                'status' => 'processing',
            ]);
    }

    public function test_get_download_ticket_status_returns_task(): void
    {
        $mockService = Mockery::mock(MediaService::class);
        $mockService->shouldReceive('getTaskStatus')
            ->once()
            ->with('task_test12345678')
            ->andReturn([
                'task_id' => 'task_test12345678',
                'status' => 'completed',
                'stage' => 'ready',
                'percent' => 100,
                'download_url' => url('/download/test-ticket-uuid'),
                'filename' => 'horizon_youtube_123456.mp4',
                'filesize' => 52428800,
                'ticket_id' => 'test-ticket-uuid',
            ]);

        $this->app->instance(MediaService::class, $mockService);

        $response = $this->getJson('/api/media/download-ticket/task_test12345678/status');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'task_id' => 'task_test12345678',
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
            ->with('task_test12345678')
            ->andReturn(true);

        $this->app->instance(MediaService::class, $mockService);

        $response = $this->postJson('/api/media/download-ticket/task_test12345678/cancel');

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
        $tempDir = storage_path('app/temp_media');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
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

        $response = $this->get("/download/{$ticketId}");
        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename=sample_download.mp4');
        $response->assertHeader('Content-Type', 'video/mp4');

        @unlink($testFile);
    }

    public function test_download_url_is_root_relative(): void
    {
        $ticketId = 'sample-uuid-ticket-456';
        $relativeUrl = route('media.download.stream', ['ticket' => $ticketId], false);
        $this->assertEquals("/download/{$ticketId}", $relativeUrl);
    }

    public function test_4k_normalized_media_streams_successfully(): void
    {
        $file4k = storage_path('app/temp_media/hzd_opt_test4k_1787241218.mp4');
        if (!file_exists($file4k)) {
            $this->markTestSkipped('4K test file not present');
        }

        $ticketId = 'test-ticket-4k-stream';
        \Illuminate\Support\Facades\Cache::put("download_ticket:{$ticketId}", [
            'file_path' => $file4k,
            'filename' => 'Horizon_4K_UltraHD_Video.mp4',
            'mime' => 'video/mp4',
            'file_size' => filesize($file4k),
            'created_at' => time(),
        ], 3600);

        $response = $this->get("/download/{$ticketId}");
        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename=Horizon_4K_UltraHD_Video.mp4');
        $response->assertHeader('Content-Type', 'video/mp4');
        $response->assertHeader('Content-Length', (string) filesize($file4k));
    }
}
