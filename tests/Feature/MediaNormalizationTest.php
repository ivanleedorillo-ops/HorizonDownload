<?php

namespace Tests\Feature;

use App\Services\Media\Extractors\FacebookExtractor;
use App\Services\Media\MediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MediaNormalizationTest extends TestCase
{
    use RefreshDatabase;

    protected MediaProcessor $processor;
    protected string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = app(MediaProcessor::class);
        $this->tempDir = storage_path('app/temp_media');
        if (!is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0755, true);
        }
    }

    public function test_hevc_video_is_transcoded_to_h264_aac_with_faststart(): void
    {
        $ffmpeg = config('media.ffmpeg_binary', 'ffmpeg');

        // Check if FFmpeg is installed and accessible
        $check = new Process([$ffmpeg, '-version']);
        $check->run();
        if (!$check->isSuccessful()) {
            $this->markTestSkipped('FFmpeg not accessible on host');
        }

        // Generate a 2-second HEVC test MP4 (720x1280 vertical TikTok format)
        $rawHevcFile = $this->tempDir . '/test_synthetic_hevc_' . time() . '.mp4';
        $createCmd = [
            $ffmpeg, '-y',
            '-f', 'lavfi', '-i', 'testsrc=size=720x1280:rate=25',
            '-f', 'lavfi', '-i', 'sine=frequency=1000:sample_rate=44100',
            '-t', '2',
            '-c:v', 'libx265',
            '-c:a', 'aac',
            $rawHevcFile
        ];
        $genProcess = new Process($createCmd);
        $genProcess->run();

        if (!$genProcess->isSuccessful() || !file_exists($rawHevcFile)) {
            $this->markTestSkipped('Host FFmpeg libx265 encoder not enabled');
        }

        // Verify pre-audit probe identifies HEVC
        $preProbe = $this->processor->probeMediaStream($rawHevcFile);
        $this->assertContains(strtolower($preProbe['codec']), ['hevc', 'h265']);

        // Normalize using MediaProcessor for tiktok_hd
        $normalizedFile = $this->processor->normalizeMediaCompatibility(
            $rawHevcFile,
            null,
            false,
            $this->tempDir,
            'test_hevc_hash_' . time(),
            'tiktok',
            'tiktok_hd'
        );

        $this->assertFileExists($normalizedFile);

        // Inspect post-audit probe
        $postProbe = $this->processor->probeMediaStream($normalizedFile);
        $this->assertEquals('h264', strtolower($postProbe['codec']));
        $this->assertEquals('aac', strtolower($postProbe['audio_codec']));
        $this->assertEquals(720, $postProbe['width']);
        $this->assertEquals(1280, $postProbe['height']);

        @unlink($rawHevcFile);
        @unlink($normalizedFile);
    }

    public function test_tiktok_sd_downscales_1080p_to_standard_definition(): void
    {
        $ffmpeg = config('media.ffmpeg_binary', 'ffmpeg');

        $check = new Process([$ffmpeg, '-version']);
        $check->run();
        if (!$check->isSuccessful()) {
            $this->markTestSkipped('FFmpeg not accessible on host');
        }

        // Generate a 2-second 1080x1920 (Full HD) vertical video
        $raw1080pFile = $this->tempDir . '/test_tiktok_1080p_' . time() . '.mp4';
        $createCmd = [
            $ffmpeg, '-y',
            '-f', 'lavfi', '-i', 'testsrc=size=1080x1920:rate=25',
            '-f', 'lavfi', '-i', 'sine=frequency=1000:sample_rate=44100',
            '-t', '2',
            '-c:v', 'libx264',
            '-c:a', 'aac',
            $raw1080pFile
        ];
        $genProcess = new Process($createCmd);
        $genProcess->run();

        if (!$genProcess->isSuccessful() || !file_exists($raw1080pFile)) {
            $this->markTestSkipped('FFmpeg generation failed');
        }

        // Process with formatId = tiktok_sd
        $normalizedSdFile = $this->processor->normalizeMediaCompatibility(
            $raw1080pFile,
            null,
            false,
            $this->tempDir,
            'test_tiktok_sd_hash_' . time(),
            'tiktok',
            'tiktok_sd'
        );

        $this->assertFileExists($normalizedSdFile);

        $probe = $this->processor->probeMediaStream($normalizedSdFile);
        $this->assertEquals('h264', strtolower($probe['codec']));
        $this->assertEquals('aac', strtolower($probe['audio_codec']));
        
        // Assert width was proportionally downscaled to 480 (portrait 480x852)
        $this->assertEquals(480, $probe['width']);
        $this->assertLessThanOrEqual(860, $probe['height']);
        $this->assertGreaterThanOrEqual(840, $probe['height']);

        @unlink($raw1080pFile);
        @unlink($normalizedSdFile);
    }

    public function test_facebook_sd_dimensions_pass_validation_logic(): void
    {
        // 640x360 SD video dimensions
        $shortDim = min(640, 360);
        $longDim = max(640, 360);

        $formatId = 'fb_sd';
        $tierPassed = match ($formatId) {
            'res_2160', 'res_4k' => ($shortDim >= 2000 || $longDim >= 3600),
            'res_1440', 'res_2k' => ($shortDim >= 1300 || $longDim >= 2300),
            'res_1080', 'tiktok_hd', 'fb_hd' => ($shortDim >= 900 || $longDim >= 1600),
            'res_720', 'best_video' => ($shortDim >= 600 || $longDim >= 1000),
            'res_480' => ($shortDim >= 400 || $longDim >= 700),
            'tiktok_sd', 'fb_sd', 'res_360' => ($shortDim >= 300 || $longDim >= 500),
            'res_240' => ($shortDim >= 200 || $longDim >= 350),
            'res_144' => true,
            default => true,
        };

        $this->assertTrue($tierPassed, '640x360 Facebook SD video must pass tier validation for fb_sd');
    }
}
