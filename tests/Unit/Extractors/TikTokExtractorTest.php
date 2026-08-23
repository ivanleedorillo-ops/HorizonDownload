<?php

namespace Tests\Unit\Extractors;

use App\Services\Media\Extractors\TikTokExtractor;
use RuntimeException;
use Tests\TestCase;

class TestableTikTokExtractor extends TikTokExtractor
{
    public ?array $mockDumpData = null;

    protected function executeYtDlpDump(string $url, ?float $overallDeadline = null): array
    {
        if ($this->mockDumpData !== null) {
            return $this->mockDumpData;
        }
        throw new RuntimeException("TestableTikTokExtractor executeYtDlpDump invoked without mock data assigned for URL: {$url}");
    }

    protected function extractViaTikWm(string $url, ?float $overallDeadline = null): array
    {
        if ($this->mockDumpData !== null) {
            return $this->mockDumpData;
        }
        throw new RuntimeException("TestableTikTokExtractor extractViaTikWm invoked without mock data assigned for URL: {$url}");
    }

}

class TikTokExtractorTest extends TestCase
{
    protected TestableTikTokExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = new TestableTikTokExtractor();
    }

    public function test_fails_immediately_if_mock_data_is_not_assigned(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TestableTikTokExtractor');

        $this->extractor->extractMetadata('https://www.tiktok.com/@creative_dancer/video/7123456789012345678');
    }

    public function test_supports_tiktok_domains(): void
    {
        $this->assertTrue($this->extractor->supports('https://www.tiktok.com/@creative_dancer/video/7123456789012345678'));
        $this->assertTrue($this->extractor->supports('https://tiktok.com/@user/video/123456'));
        $this->assertTrue($this->extractor->supports('https://vt.tiktok.com/ZS8y12345/'));
        $this->assertTrue($this->extractor->supports('https://vm.tiktok.com/ZM8y12345/'));
        $this->assertTrue($this->extractor->supports('https://m.tiktok.com/v/123456.html'));

        $this->assertFalse($this->extractor->supports('https://www.youtube.com/watch?v=123'));
        $this->assertFalse($this->extractor->supports('https://www.facebook.com/reel/123'));
    }

    public function test_platform_slug_is_tiktok(): void
    {
        $this->assertSame('tiktok', $this->extractor->getPlatformSlug());
    }

    public function test_extracts_portrait_metadata_from_fixture(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/tiktok_video_portrait.json';
        $this->extractor->mockDumpData = json_decode(file_get_contents($fixturePath), true);

        $dto = $this->extractor->extractMetadata('https://www.tiktok.com/@creative_dancer/video/7123456789012345678');

        $this->assertSame('tiktok', $dto->platformSlug);
        $this->assertSame('TikTok', $dto->platformName);
        $this->assertSame('Creative TikTok Dance and Trends #viral #fyp', $dto->title);
        $this->assertSame('creative_dancer', $dto->author);
        $this->assertSame(25, $dto->durationSeconds);
        $this->assertSame('00:25', $dto->durationFormatted);

        $formatIds = array_map(fn($f) => $f->formatId, $dto->formats);
        $this->assertContains('tiktok_hd', $formatIds);
        $this->assertContains('tiktok_sd', $formatIds);
        $this->assertContains('audio_mp3', $formatIds);

        // Check HD format maintains portrait aspect ratio (width=1080, height=1920)
        $hdFormat = collect($dto->formats)->firstWhere('formatId', 'tiktok_hd');
        $this->assertNotNull($hdFormat);
        $this->assertSame(1920, $hdFormat->height);
        $this->assertSame(1080, $hdFormat->width);

        // Check SD format downscaled proportionally
        $sdFormat = collect($dto->formats)->firstWhere('formatId', 'tiktok_sd');
        $this->assertNotNull($sdFormat);
        $this->assertSame(960, $sdFormat->height);
        $this->assertSame(540, $sdFormat->width);
    }

    public function test_extracts_hevc_metadata_from_fixture(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/tiktok_video_hevc.json';
        $this->extractor->mockDumpData = json_decode(file_get_contents($fixturePath), true);

        $dto = $this->extractor->extractMetadata('https://www.tiktok.com/@hevc_creator/video/7987654321098765432');

        $this->assertSame('tiktok', $dto->platformSlug);
        $this->assertSame('High Efficiency TikTok Video', $dto->title);
        $this->assertSame('hevc_creator', $dto->author);
        $this->assertSame(18, $dto->durationSeconds);
        $this->assertSame('00:18', $dto->durationFormatted);

        // Check HD portrait dimensions (720x1280)
        $hdFormat = collect($dto->formats)->firstWhere('formatId', 'tiktok_hd');
        $this->assertNotNull($hdFormat);
        $this->assertSame(1280, $hdFormat->height);
        $this->assertSame(720, $hdFormat->width);

        // Check SD portrait dimensions (360x640)
        $sdFormat = collect($dto->formats)->firstWhere('formatId', 'tiktok_sd');
        $this->assertNotNull($sdFormat);
        $this->assertSame(640, $sdFormat->height);
        $this->assertSame(360, $sdFormat->width);

        // Characterize limitation of current MediaFormatDTO:
        // Current DTO omits the source video codec ('hevc'), treating all MP4 selections identically.
        // In Phase 2, this is retained internally to plan direct delivery vs prepared HEVC->H.264 transcode.
        $this->assertSame('mp4', $hdFormat->extension);
    }

    public function test_resolves_tiktok_download_contracts(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/tiktok_video_portrait.json';
        $this->extractor->mockDumpData = json_decode(file_get_contents($fixturePath), true);

        $video = $this->extractor->resolveDownload('https://www.tiktok.com/@user/video/123', 'tiktok_hd');
        $this->assertSame('process_video', $video['type']);
        $this->assertSame('tiktok_hd', $video['format_id']);
        $this->assertSame('video/mp4', $video['mime']);

        $audio = $this->extractor->resolveDownload('https://www.tiktok.com/@user/video/123', 'audio_mp3');
        $this->assertSame('process_audio', $audio['type']);
        $this->assertSame('audio/mpeg', $audio['mime']);
    }
}
