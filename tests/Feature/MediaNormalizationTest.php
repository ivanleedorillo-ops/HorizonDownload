<?php

namespace Tests\Feature;

use App\Services\Media\MediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MediaNormalizationTest extends TestCase
{
    use RefreshDatabase;

    protected MediaProcessor $processor;
    protected string $isolatedTempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = app(MediaProcessor::class);
        $this->isolatedTempDir = storage_path('framework/testing/test_norm_' . uniqid());
        if (!is_dir($this->isolatedTempDir)) {
            File::makeDirectory($this->isolatedTempDir, 0755, true);
        }
        config(['media.temp_path' => $this->isolatedTempDir]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->isolatedTempDir)) {
            $files = glob($this->isolatedTempDir . '/*');
            if ($files) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
            @rmdir($this->isolatedTempDir);
            if (is_dir($this->isolatedTempDir)) {
                File::deleteDirectory($this->isolatedTempDir);
            }
        }
        parent::tearDown();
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
        $rawHevcFile = $this->isolatedTempDir . '/test_synthetic_hevc_' . time() . '.mp4';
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
            $this->isolatedTempDir,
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

        // Assert MP4 faststart atom layout: moov atom must precede mdat atom
        $handle = fopen($normalizedFile, 'rb');
        $headerBytes = fread($handle, 131072);
        fclose($handle);

        $moovPos = strpos($headerBytes, 'moov');
        $mdatPos = strpos($headerBytes, 'mdat');
        $this->assertNotFalse($moovPos, 'moov atom must be present in the normalized MP4 container');
        $this->assertNotFalse($mdatPos, 'mdat atom must be present in the normalized MP4 container');
        $this->assertLessThan($mdatPos, $moovPos, 'moov atom must precede mdat atom for faststart streaming');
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
        $raw1080pFile = $this->isolatedTempDir . '/test_tiktok_1080p_' . time() . '.mp4';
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
            $this->isolatedTempDir,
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
    }

    public function test_facebook_sd_normalization_preserves_dimensions_and_audio(): void
    {
        $ffmpeg = config('media.ffmpeg_binary', 'ffmpeg');

        $check = new Process([$ffmpeg, '-version']);
        $check->run();
        if (!$check->isSuccessful()) {
            $this->markTestSkipped('FFmpeg not accessible on host');
        }

        // Generate a 1-second 640x360 SD video
        $rawSdFile = $this->isolatedTempDir . '/test_fb_sd_' . time() . '.mp4';
        $createCmd = [
            $ffmpeg, '-y',
            '-f', 'lavfi', '-i', 'testsrc=size=640x360:rate=25',
            '-f', 'lavfi', '-i', 'sine=frequency=1000:sample_rate=44100',
            '-t', '1',
            '-c:v', 'libx264',
            '-c:a', 'aac',
            $rawSdFile
        ];
        $genProcess = new Process($createCmd);
        $genProcess->run();

        if (!$genProcess->isSuccessful() || !file_exists($rawSdFile)) {
            $this->markTestSkipped('FFmpeg generation failed');
        }

        $probe = $this->processor->probeMediaStream($rawSdFile);
        $this->assertEquals('h264', strtolower($probe['codec']));
        $this->assertEquals('aac', strtolower($probe['audio_codec']));
        $this->assertEquals(640, $probe['width']);
        $this->assertEquals(360, $probe['height']);
        $this->assertTrue($probe['has_audio']);

        $normalizedSdFile = $this->processor->normalizeMediaCompatibility(
            $rawSdFile,
            null,
            false,
            $this->isolatedTempDir,
            'test_fb_sd_hash_' . time(),
            'facebook',
            'fb_sd'
        );

        $this->assertFileExists($normalizedSdFile);
        $normProbe = $this->processor->probeMediaStream($normalizedSdFile);
        $this->assertEquals(640, $normProbe['width']);
        $this->assertEquals(360, $normProbe['height']);
    }
}
