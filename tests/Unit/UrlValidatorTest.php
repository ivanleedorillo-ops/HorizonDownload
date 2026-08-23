<?php

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableUrlValidator;

class UrlValidatorTest extends TestCase
{
    protected TestableUrlValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new TestableUrlValidator();
    }

    public function test_normalizes_standard_https_urls(): void
    {
        $url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&utm_source=twitter&fbclid=12345';
        $normalized = $this->validator->validateAndNormalize($url);

        $this->assertStringStartsWith('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $normalized);
        $this->assertStringNotContainsString('utm_source', $normalized);
        $this->assertStringNotContainsString('fbclid', $normalized);
    }

    public function test_blocks_localhost_and_private_ip_ssrf(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validator->validateAndNormalize('http://localhost:8000/admin');
    }

    public function test_blocks_loopback_ip(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validator->validateAndNormalize('http://127.0.0.1/sensitive');
    }

    public function test_blocks_cloud_metadata_ip(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validator->validateAndNormalize('http://169.254.169.254/latest/meta-data/');
    }

    public function test_blocks_private_rfc1918_ips(): void
    {
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('10.0.0.1'));
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('192.168.1.100'));
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('172.16.0.5'));
        $this->assertFalse($this->validator->isPrivateOrRestrictedIp('8.8.8.8'));
    }

    public function test_rejects_malformed_url_syntax(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validator->validateAndNormalize('not-a-valid-url');
    }
}
