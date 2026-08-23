<?php

namespace Tests\Unit\Extractors;

use App\Exceptions\MediaUnavailableException;
use App\Services\Media\Extractors\YouTubeExtractor;
use RuntimeException;
use Tests\TestCase;

class TestableYouTubeExtractor extends YouTubeExtractor
{
    public ?array $mockDumpData = null;

    protected function executeYtDlpDump(string $url, ?float $overallDeadline = null): array
    {
        if ($this->mockDumpData !== null) {
            return $this->mockDumpData;
        }
        throw new RuntimeException("TestableYouTubeExtractor invoked without mock data assigned for URL: {$url}");
    }

}

class YouTubeExtractorTest extends TestCase
{
    protected TestableYouTubeExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = new TestableYouTubeExtractor();
    }

    public function test_fails_immediately_if_mock_data_is_not_assigned(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TestableYouTubeExtractor invoked without mock data assigned');

        $this->extractor->extractMetadata('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
    }

    public function test_supports_youtube_domains(): void
    {
        $this->assertTrue($this->extractor->supports('https://www.youtube.com/watch?v=dQw4w9WgXcQ'));
        $this->assertTrue($this->extractor->supports('https://youtube.com/watch?v=dQw4w9WgXcQ'));
        $this->assertTrue($this->extractor->supports('https://m.youtube.com/watch?v=dQw4w9WgXcQ'));
        $this->assertTrue($this->extractor->supports('https://youtu.be/dQw4w9WgXcQ'));
        $this->assertTrue($this->extractor->supports('https://music.youtube.com/watch?v=dQw4w9WgXcQ'));

        $this->assertFalse($this->extractor->supports('https://www.tiktok.com/@user/video/123'));
        $this->assertFalse($this->extractor->supports('https://www.facebook.com/watch?v=123'));
        $this->assertFalse($this->extractor->supports('https://vimeo.com/123456'));
    }

    public function test_platform_slug_is_youtube(): void
    {
        $this->assertSame('youtube', $this->extractor->getPlatformSlug());
    }

    public function test_extracts_adaptive_metadata_from_fixture(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/youtube_video_adaptive.json';
        $fixtureJson = json_decode(file_get_contents($fixturePath), true);
        $this->extractor->mockDumpData = $fixtureJson;

        $dto = $this->extractor->extractMetadata('https://www.youtube.com/watch?v=dQw4w9WgXcQ');

        $this->assertSame('youtube', $dto->platformSlug);
        $this->assertSame('YouTube', $dto->platformName);
        $this->assertSame('Rick Astley - Never Gonna Give You Up (Official Music Video)', $dto->title);
        $this->assertSame('Rick Astley', $dto->author);
        $this->assertSame(213, $dto->durationSeconds);
        $this->assertSame('03:33', $dto->durationFormatted);

        $formatIds = array_map(fn($f) => $f->formatId, $dto->formats);
        $this->assertContains('res_2160', $formatIds);
        $this->assertContains('res_1440', $formatIds);
        $this->assertContains('res_1080', $formatIds);
        $this->assertContains('res_720', $formatIds);
        $this->assertContains('res_480', $formatIds);
        $this->assertContains('res_360', $formatIds);
        $this->assertContains('res_240', $formatIds);
        $this->assertContains('audio_mp3', $formatIds);

        // Verify audio_mp3 format characteristics
        $mp3Format = collect($dto->formats)->firstWhere('formatId', 'audio_mp3');
        $this->assertNotNull($mp3Format);
        $this->assertSame('mp3', $mp3Format->extension);
        $this->assertFalse($mp3Format->hasVideo);
        $this->assertTrue($mp3Format->hasAudio);
    }

    public function test_extracts_progressive_combined_h264_aac_formats_from_fixture(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/youtube_video_progressive.json';
        $fixtureJson = json_decode(file_get_contents($fixturePath), true);
        $this->extractor->mockDumpData = $fixtureJson;

        $dto = $this->extractor->extractMetadata('https://www.youtube.com/watch?v=progressiveSample');

        $this->assertSame('youtube', $dto->platformSlug);
        $this->assertSame('Progressive Test Video', $dto->title);
        $this->assertSame('Progressive Channel', $dto->author);
        $this->assertSame(60, $dto->durationSeconds);
        $this->assertSame('01:00', $dto->durationFormatted);

        $formatIds = array_map(fn($f) => $f->formatId, $dto->formats);
        $this->assertContains('res_720', $formatIds);
        $this->assertContains('res_360', $formatIds);
        $this->assertContains('audio_mp3', $formatIds);

        // Check 720p format
        $f720 = collect($dto->formats)->firstWhere('formatId', 'res_720');
        $this->assertNotNull($f720);
        $this->assertSame(720, $f720->height);
        $this->assertSame(1280, $f720->width);
        $this->assertSame(15000000, $f720->filesize);
        $this->assertSame('mp4', $f720->extension);

        // Check 360p format
        $f360 = collect($dto->formats)->firstWhere('formatId', 'res_360');
        $this->assertNotNull($f360);
        $this->assertSame(360, $f360->height);
        $this->assertSame(640, $f360->width);
        $this->assertSame(7000000, $f360->filesize);

        // Characterize limitation of current MediaFormatDTO:
        // Current DTO only retains generalized formatId ('res_720'), omitting source format id ('22')
        // and codec strings ('avc1.64001F', 'mp4a.40.2'). This is addressed in Phase 2 selection models.
        $this->assertSame('res_720', $f720->formatId);
    }

    public function test_rejects_media_exceeding_max_duration(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/youtube_video_adaptive.json';
        $fixtureJson = json_decode(file_get_contents($fixturePath), true);
        // Exceed max duration (default 14400s / 4 hours)
        $fixtureJson['duration'] = 20000;
        $this->extractor->mockDumpData = $fixtureJson;

        $this->expectException(MediaUnavailableException::class);
        $this->expectExceptionMessage('exceeds the maximum allowable duration');

        $this->extractor->extractMetadata('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
    }

    public function test_resolves_download_video_and_audio_contracts(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/youtube_video_adaptive.json';
        $this->extractor->mockDumpData = json_decode(file_get_contents($fixturePath), true);

        $videoResolution = $this->extractor->resolveDownload('https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'res_1080');
        $this->assertSame('process_video', $videoResolution['type']);
        $this->assertSame('res_1080', $videoResolution['format_id']);
        $this->assertSame('video/mp4', $videoResolution['mime']);
        $this->assertStringEndsWith('.mp4', $videoResolution['filename']);

        $audioResolution = $this->extractor->resolveDownload('https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'audio_mp3');
        $this->assertSame('process_audio', $audioResolution['type']);
        $this->assertSame('audio/mpeg', $audioResolution['mime']);
        $this->assertStringEndsWith('.mp3', $audioResolution['filename']);
    }
}
