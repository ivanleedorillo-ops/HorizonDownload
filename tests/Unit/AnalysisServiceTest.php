<?php

namespace Tests\Unit;

use App\Services\Media\AnalysisService;
use App\Services\Media\DTOs\MediaFormatDTO;
use App\Services\Media\DTOs\MediaMetadataDTO;
use Tests\TestCase;

class AnalysisServiceTest extends TestCase
{
    protected AnalysisService $analysisService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analysisService = new AnalysisService();
    }

    protected function createSampleMetadata(int $formatCount = 3): MediaMetadataDTO
    {
        $formats = [];
        for ($i = 1; $i <= $formatCount; $i++) {
            $height = 360 * $i;
            $formats[] = new MediaFormatDTO(
                formatId: "res_{$height}",
                extension: 'mp4',
                qualityLabel: "{$height}p HD",
                filesize: 1048576 * $i,
                filesizeHuman: "{$i} MB",
                hasVideo: true,
                hasAudio: true,
                height: $height,
                width: (int) ($height * 16 / 9)
            );
        }

        return new MediaMetadataDTO(
            platformSlug: 'youtube',
            platformName: 'YouTube',
            title: 'Test Video',
            thumbnail: 'https://example.com/thumb.jpg',
            durationSeconds: 120,
            durationFormatted: '02:00',
            author: 'Test Creator',
            originalUrl: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            formats: $formats
        );
    }

    public function test_create_analysis_issues_cryptographic_analysis_and_selection_ids(): void
    {
        $metadata = $this->createSampleMetadata(2);
        $result = $this->analysisService->createAnalysis($metadata, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube');

        $this->assertArrayHasKey('analysis_id', $result);
        $this->assertArrayHasKey('expires_at', $result);
        $this->assertArrayHasKey('selections', $result);
        $this->assertMatchesRegularExpression('/^an_[a-f0-9]{32}$/', $result['analysis_id']);
        $this->assertGreaterThan(now()->timestamp, $result['expires_at']);

        $this->assertCount(2, $result['selections']);
        foreach ($result['selections'] as $sel) {
            $this->assertArrayHasKey('selection_id', $sel);
            $this->assertMatchesRegularExpression('/^sel_[a-f0-9]{24}$/', $sel['selection_id']);
            $this->assertArrayHasKey('label', $sel);
            $this->assertArrayHasKey('resolution', $sel);
        }
    }

    public function test_resolve_selection_returns_verified_internal_definition(): void
    {
        $metadata = $this->createSampleMetadata(2);
        $analysis = $this->analysisService->createAnalysis($metadata, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube');

        $analysisId = $analysis['analysis_id'];
        $selectionId = $analysis['selections'][0]['selection_id'];

        $resolved = $this->analysisService->resolveSelection($analysisId, $selectionId);

        $this->assertNotNull($resolved);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $resolved['analysis']['source_url']);
        $this->assertSame('youtube', $resolved['analysis']['platform']);
        $this->assertSame('res_360', $resolved['selection']['format_id']);
        $this->assertSame($selectionId, $resolved['selection']['selection_id']);
    }

    public function test_resolve_selection_fails_closed_for_unknown_analysis_id(): void
    {
        $resolved = $this->analysisService->resolveSelection('an_00000000000000000000000000000000', 'sel_000000000000000000000000');
        $this->assertNull($resolved);
    }

    public function test_resolve_selection_fails_closed_for_unknown_selection_id(): void
    {
        $metadata = $this->createSampleMetadata(1);
        $analysis = $this->analysisService->createAnalysis($metadata, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube');

        $resolved = $this->analysisService->resolveSelection($analysis['analysis_id'], 'sel_nonexistent_selection_id');
        $this->assertNull($resolved);
    }

    public function test_selection_from_different_analysis_is_rejected(): void
    {
        $metadataA = $this->createSampleMetadata(1);
        $analysisA = $this->analysisService->createAnalysis($metadataA, 'https://www.youtube.com/watch?v=videoA', 'youtube');

        $metadataB = $this->createSampleMetadata(1);
        $analysisB = $this->analysisService->createAnalysis($metadataB, 'https://www.youtube.com/watch?v=videoB', 'youtube');

        $selectionFromB = $analysisB['selections'][0]['selection_id'];

        // Attempt to resolve selection from B inside analysis A
        $resolved = $this->analysisService->resolveSelection($analysisA['analysis_id'], $selectionFromB);
        $this->assertNull($resolved);
    }

    public function test_expired_analysis_returns_null(): void
    {
        $metadata = $this->createSampleMetadata(1);
        $analysis = $this->analysisService->createAnalysis($metadata, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube');

        // Travel past default TTL (1800s + 10s)
        $this->travel(1810)->seconds();

        $resolved = $this->analysisService->resolveSelection($analysis['analysis_id'], $analysis['selections'][0]['selection_id']);
        $this->assertNull($resolved);
    }

    public function test_excessive_selections_are_bounded(): void
    {
        config(['media.max_selections_per_analysis' => 5]);

        $metadata = $this->createSampleMetadata(10);
        $result = $this->analysisService->createAnalysis($metadata, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube');

        $this->assertCount(5, $result['selections']);
    }
}
