<?php

namespace Tests\Unit\Extractors;

use App\Services\Media\Extractors\FacebookExtractor;
use RuntimeException;
use Tests\TestCase;

class TestableFacebookExtractor extends FacebookExtractor
{
    public ?array $mockDumpData = null;

    protected function executeYtDlpDump(string $url, ?float $overallDeadline = null): array
    {
        if ($this->mockDumpData !== null) {
            return $this->mockDumpData;
        }
        throw new RuntimeException("TestableFacebookExtractor invoked without mock data assigned for URL: {$url}");
    }

}

class FacebookExtractorTest extends TestCase
{
    protected TestableFacebookExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = new TestableFacebookExtractor();
    }

    public function test_fails_immediately_if_mock_data_is_not_assigned(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TestableFacebookExtractor invoked without mock data assigned');

        $this->extractor->extractMetadata('https://www.facebook.com/watch/?v=10158912345678901');
    }

    public function test_supports_facebook_domains(): void
    {
        $this->assertTrue($this->extractor->supports('https://www.facebook.com/watch/?v=10158912345678901'));
        $this->assertTrue($this->extractor->supports('https://facebook.com/reel/123456789'));
        $this->assertTrue($this->extractor->supports('https://fb.watch/abcdef123/'));
        $this->assertTrue($this->extractor->supports('https://m.facebook.com/story.php?story_fbid=123'));
        $this->assertTrue($this->extractor->supports('https://web.facebook.com/watch/?v=123'));

        $this->assertFalse($this->extractor->supports('https://www.youtube.com/watch?v=123'));
        $this->assertFalse($this->extractor->supports('https://www.tiktok.com/@user/video/123'));
    }

    public function test_platform_slug_is_facebook(): void
    {
        $this->assertSame('facebook', $this->extractor->getPlatformSlug());
    }

    public function test_extracts_metadata_from_fixture(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/facebook_video_sd_hd.json';
        $this->extractor->mockDumpData = json_decode(file_get_contents($fixturePath), true);

        $dto = $this->extractor->extractMetadata('https://www.facebook.com/watch/?v=10158912345678901');

        $this->assertSame('facebook', $dto->platformSlug);
        $this->assertSame('Facebook', $dto->platformName);
        $this->assertSame('Inspiring Facebook Community Reel', $dto->title);
        $this->assertSame('Community Group', $dto->author);
        $this->assertSame(45, $dto->durationSeconds);
        $this->assertSame('00:45', $dto->durationFormatted);

        $formatIds = array_map(fn($f) => $f->formatId, $dto->formats);
        $this->assertContains('res_1080', $formatIds);
        $this->assertContains('fb_sd', $formatIds);
        $this->assertContains('audio_mp3', $formatIds);

        // Validate 1080p format
        $hdFormat = collect($dto->formats)->firstWhere('formatId', 'res_1080');
        $this->assertNotNull($hdFormat);
        $this->assertSame(1080, $hdFormat->height);
        $this->assertSame(1920, $hdFormat->width);

        // Validate SD format
        $sdFormat = collect($dto->formats)->firstWhere('formatId', 'fb_sd');
        $this->assertNotNull($sdFormat);
        $this->assertSame(360, $sdFormat->height);
        $this->assertSame(640, $sdFormat->width);
    }

    public function test_resolves_facebook_download_contracts(): void
    {
        $fixturePath = dirname(__DIR__, 2) . '/Fixtures/facebook_video_sd_hd.json';
        $this->extractor->mockDumpData = json_decode(file_get_contents($fixturePath), true);

        $video = $this->extractor->resolveDownload('https://www.facebook.com/watch/?v=123', 'res_1080');
        $this->assertSame('process_video', $video['type']);
        $this->assertSame('res_1080', $video['format_id']);
        $this->assertSame('video/mp4', $video['mime']);

        $audio = $this->extractor->resolveDownload('https://www.facebook.com/watch/?v=123', 'audio_mp3');
        $this->assertSame('process_audio', $audio['type']);
        $this->assertSame('audio/mpeg', $audio['mime']);
    }
}
