<?php

namespace Tests\Unit;

use Tests\TestCase;

class TlsVerificationTest extends TestCase
{
    public function test_base_extractor_command_does_not_contain_no_check_certificates(): void
    {
        $baseExtractorFile = file_get_contents(app_path('Services/Media/Extractors/BaseExtractor.php'));
        $this->assertStringNotContainsString('--no-check-certificates', $baseExtractorFile);
    }

    public function test_media_processor_does_not_contain_no_check_certificates(): void
    {
        $processorFile = file_get_contents(app_path('Services/Media/MediaProcessor.php'));
        $this->assertStringNotContainsString('--no-check-certificates', $processorFile);
    }

    public function test_tiktok_extractor_enforces_curl_tls_peer_and_host_verification(): void
    {
        $extractorFile = file_get_contents(app_path('Services/Media/Extractors/TikTokExtractor.php'));
        $this->assertStringContainsString('CURLOPT_SSL_VERIFYPEER, true', $extractorFile);
        $this->assertStringContainsString('CURLOPT_SSL_VERIFYHOST, 2', $extractorFile);
        $this->assertStringNotContainsString('CURLOPT_SSL_VERIFYPEER, false', $extractorFile);
    }

    public function test_safe_redirect_resolver_enforces_tls_verification(): void
    {
        $resolverFile = file_get_contents(app_path('Services/Security/SafeRedirectResolver.php'));
        $this->assertStringContainsString('CURLOPT_SSL_VERIFYPEER, true', $resolverFile);
        $this->assertStringContainsString('CURLOPT_SSL_VERIFYHOST, 2', $resolverFile);
        $this->assertStringNotContainsString('CURLOPT_SSL_VERIFYPEER, false', $resolverFile);
    }

    public function test_insecure_curl_options_are_absent_across_entire_app(): void
    {
        $files = \Illuminate\Support\Facades\File::allFiles(app_path());
        foreach ($files as $file) {
            $content = file_get_contents($file->getRealPath());
            $this->assertStringNotContainsString('CURLOPT_SSL_VERIFYPEER, false', $content, "File {$file->getRelativePathname()} contains CURLOPT_SSL_VERIFYPEER => false");
            $this->assertStringNotContainsString('CURLOPT_FOLLOWLOCATION, true', $content, "File {$file->getRelativePathname()} contains CURLOPT_FOLLOWLOCATION => true");
            $this->assertStringNotContainsString('--no-check-certificates', $content, "File {$file->getRelativePathname()} contains --no-check-certificates");
        }
    }
}
