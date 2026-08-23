<?php

namespace Tests\Feature;

use App\Models\MediaPreparation;
use App\Services\Media\AnalysisService;
use App\Services\Media\DTOs\MediaFormatDTO;
use App\Services\Media\DTOs\MediaMetadataDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TaskCapabilityAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_download_ticket_flow_with_capability_token_and_status_verification(): void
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

        // 1. Create ticket -> returns task_id and task_token
        $response = $this->postJson('/api/media/download-ticket', [
            'analysis_id' => $analysisId,
            'selection_id' => $selectionId,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'async',
                'task_id',
                'task_token',
                'status',
                'stage',
            ]);

        $taskId = $response->json('task_id');
        $taskToken = $response->json('task_token');

        $this->assertNotEmpty($taskId);
        $this->assertNotEmpty($taskToken);

        // 2. Poll without token header -> 404
        $unauthResp = $this->getJson("/api/media/download-ticket/{$taskId}/status");
        $unauthResp->assertStatus(404);

        // 3. Poll with invalid token -> 404
        $badTokenResp = $this->getJson("/api/media/download-ticket/{$taskId}/status", [
            'X-Preparation-Token' => 'invalid_random_token_12345',
        ]);
        $badTokenResp->assertStatus(404);

        // 4. Poll with valid token -> 200
        $validResp = $this->getJson("/api/media/download-ticket/{$taskId}/status", [
            'X-Preparation-Token' => $taskToken,
        ]);
        $validResp->assertStatus(200)
            ->assertJson([
                'success' => true,
                'task_id' => $taskId,
                'status' => 'queued',
            ]);

        // 5. Cancel with invalid token -> 404
        $badCancelResp = $this->postJson("/api/media/download-ticket/{$taskId}/cancel", [], [
            'X-Preparation-Token' => 'wrong_token',
        ]);
        $badCancelResp->assertStatus(404);

        // 6. Cancel with valid token -> 200
        $validCancelResp = $this->postJson("/api/media/download-ticket/{$taskId}/cancel", [], [
            'X-Preparation-Token' => $taskToken,
        ]);
        $validCancelResp->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Download preparation task has been cancelled.',
            ]);

        $prep = MediaPreparation::where('public_id', $taskId)->first();
        $this->assertEquals(MediaPreparation::STATUS_CANCELLED, $prep->status);
    }

    public function test_expired_capability_token_returns_404_non_enumerating(): void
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
            'selection_id' => $analysis['selections'][0]['selection_id'],
        ]);

        $taskId = $response->json('task_id');
        $taskToken = $response->json('task_token');

        // Travel 2 hours into future
        $this->travel(2)->hours();

        $pollResp = $this->getJson("/api/media/download-ticket/{$taskId}/status", [
            'X-Preparation-Token' => $taskToken,
        ]);
        $pollResp->assertStatus(404);

        $cancelResp = $this->postJson("/api/media/download-ticket/{$taskId}/cancel", [], [
            'X-Preparation-Token' => $taskToken,
        ]);
        $cancelResp->assertStatus(404);
    }

    public function test_legacy_progress_endpoint_returns_410_gone(): void
    {
        $response = $this->getJson('/api/media/download-progress/some_progress_key_123');
        $response->assertStatus(410)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'ENDPOINT_DEPRECATED',
                ],
            ]);
    }
}
