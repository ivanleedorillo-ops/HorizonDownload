<?php

namespace Tests\Unit;

use App\Services\Media\MediaProcessor;
use PHPUnit\Framework\TestCase;

class MediaProcessorCodecTest extends TestCase
{
    protected MediaProcessor $processor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = new MediaProcessor();
    }

    public function test_build_format_selector_for_facebook_sd_supports_360p_and_progressive(): void
    {
        $selector = $this->processor->buildFormatSelector('fb_sd');
        
        $this->assertStringContainsString('height<=480', $selector);
        $this->assertStringContainsString('height<=360', $selector);
        $this->assertStringContainsString('best[height<=480]', $selector);
        $this->assertStringContainsString('best[height<=360]', $selector);
    }

    public function test_build_format_selector_for_youtube_tiers(): void
    {
        $selector4k = $this->processor->buildFormatSelector('res_2160');
        $this->assertStringContainsString('height=2160', $selector4k);

        $selector1080 = $this->processor->buildFormatSelector('res_1080');
        $this->assertStringContainsString('height=1080', $selector1080);

        $selector720 = $this->processor->buildFormatSelector('res_720');
        $this->assertStringContainsString('height=720', $selector720);

        $selector360 = $this->processor->buildFormatSelector('res_360');
        $this->assertStringContainsString('height=360', $selector360);
    }
}
