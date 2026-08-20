<?php

namespace Tests\Unit;

use App\Exceptions\UnsupportedPlatformException;
use App\Models\Platform;
use App\Services\Media\PlatformDetector;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformDetectorTest extends TestCase
{
    use RefreshDatabase;

    protected PlatformDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        $this->detector = new PlatformDetector();
    }

    public function test_detects_youtube_urls(): void
    {
        $res1 = $this->detector->detect('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
        $this->assertEquals('youtube', $res1['slug']);

        $res2 = $this->detector->detect('https://youtu.be/dQw4w9WgXcQ');
        $this->assertEquals('youtube', $res2['slug']);
    }

    public function test_detects_tiktok_urls(): void
    {
        $res = $this->detector->detect('https://www.tiktok.com/@creator/video/123456789');
        $this->assertEquals('tiktok', $res['slug']);
    }

    public function test_detects_facebook_urls(): void
    {
        $res = $this->detector->detect('https://www.facebook.com/watch/?v=123456789');
        $this->assertEquals('facebook', $res['slug']);
    }

    public function test_throws_on_unsupported_platform(): void
    {
        $this->expectException(UnsupportedPlatformException::class);
        $this->detector->detect('https://unknown-random-site.com/video/123');
    }
}
