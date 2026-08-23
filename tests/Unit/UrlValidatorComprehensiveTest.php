<?php

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableUrlValidator;

class UrlValidatorComprehensiveTest extends TestCase
{
    protected TestableUrlValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new TestableUrlValidator();
    }

    public function test_normalizes_and_strips_all_common_tracking_parameters(): void
    {
        $url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&utm_source=fb&utm_medium=cpc&utm_campaign=spring&utm_term=music&utm_content=v1&fbclid=IwAR123&gclid=Cj0KCQ&msclkid=abc&igshid=def&_ga=GA1.2&mc_cid=123&mc_eid=456';
        $normalized = $this->validator->validateAndNormalize($url);

        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $normalized);
    }

    public function test_preserves_legitimate_media_query_parameters(): void
    {
        $url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s&list=PL12345';
        $normalized = $this->validator->validateAndNormalize($url);

        $this->assertStringContainsString('v=dQw4w9WgXcQ', $normalized);
        $this->assertStringContainsString('t=42s', $normalized);
        $this->assertStringContainsString('list=PL12345', $normalized);
    }

    public function test_rejects_disallowed_schemes(): void
    {
        $disallowed = [
            'ftp://example.com/video.mp4',
            'file:///etc/passwd',
            'gopher://gopher.example.com',
            'javascript:alert(1)',
            'data:text/html,<html>',
            'php://filter/read=convert.base64-encode/resource=index.php',
        ];

        foreach ($disallowed as $badUrl) {
            try {
                $this->validator->validateAndNormalize($badUrl);
                $this->fail("Expected InvalidArgumentException for scheme in: {$badUrl}");
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_rejects_excessive_url_length(): void
    {
        $longUrl = 'https://www.youtube.com/watch?v=' . str_repeat('a', 2050);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid URL length');
        $this->validator->validateAndNormalize($longUrl);
    }

    public function test_blocks_internal_and_cloud_metadata_hosts(): void
    {
        $forbiddenHosts = [
            'localhost',
            '127.0.0.1',
            '0.0.0.0',
            '::1',
            'ip6-localhost',
            'ip6-loopback',
            'instance-data',
            'metadata.google.internal',
            'metadata.aws',
            'server.local',
            'cluster.internal',
            'router.lan',
            'test.onion',
        ];

        foreach ($forbiddenHosts as $host) {
            $this->assertTrue(
                $this->validator->isForbiddenHost($host),
                "Expected host {$host} to be recognized as forbidden."
            );
        }
    }

    public function test_blocks_simulated_dns_resolution_to_private_ips(): void
    {
        $this->validator->customDnsMap = [
            'attacker-redirect.example.com' => ['10.0.0.5'],
            'cloud-metadata-spoof.example.com' => ['169.254.169.254'],
            'loopback-spoof.example.com' => ['127.0.0.1'],
            'cgnat-spoof.example.com' => ['100.64.1.1'],
        ];

        foreach (array_keys($this->validator->customDnsMap) as $fakeHost) {
            try {
                $this->validator->validateAndNormalize("https://{$fakeHost}/video/123");
                $this->fail("Expected InvalidArgumentException for DNS resolving to private IP: {$fakeHost}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('resolves to a restricted internal IP address', $e->getMessage());
            }
        }
    }

    public function test_blocks_ipv4_restricted_ranges(): void
    {
        $privateIps = [
            '127.0.0.1',       // Loopback
            '127.255.255.255', // Loopback end
            '10.0.0.1',        // RFC 1918 Class A
            '10.254.254.254',
            '172.16.0.1',      // RFC 1918 Class B
            '172.31.255.255',
            '192.168.1.1',     // RFC 1918 Class C
            '192.168.254.254',
            '169.254.169.254', // Link-local / Cloud metadata
            '100.64.0.1',      // CGNAT RFC 6598
            '192.0.2.1',       // TEST-NET-1
            '198.51.100.1',    // TEST-NET-2
            '203.0.113.1',     // TEST-NET-3
            '224.0.0.1',       // Multicast
            '240.0.0.1',       // Reserved
            '255.255.255.255', // Broadcast
            '0.0.0.0',         // Current network
        ];

        foreach ($privateIps as $ip) {
            $this->assertTrue(
                $this->validator->isPrivateOrRestrictedIp($ip),
                "Expected IP {$ip} to be identified as restricted."
            );
        }

        $publicIps = [
            '8.8.8.8',
            '1.1.1.1',
            '142.250.190.46',
            '157.240.241.35',
        ];

        foreach ($publicIps as $ip) {
            $this->assertFalse(
                $this->validator->isPrivateOrRestrictedIp($ip),
                "Expected IP {$ip} to be identified as public."
            );
        }
    }

    public function test_blocks_ipv6_restricted_ranges(): void
    {
        $privateIpv6s = [
            '::1',                   // Loopback
            'fe80::1',               // Link-local
            'fe80::1234:5678:9abc',
            'fc00::1',               // Unique local
            'fd00::1234',            // Unique local
        ];

        foreach ($privateIpv6s as $ip) {
            $this->assertTrue(
                $this->validator->isPrivateOrRestrictedIp($ip),
                "Expected IPv6 {$ip} to be identified as restricted."
            );
        }

        // Public Google DNS IPv6
        $this->assertFalse($this->validator->isPrivateOrRestrictedIp('2001:4860:4860::8888'));
    }

    public function test_fails_closed_on_unconfigured_hostname_in_test_mode(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unmapped host');

        // Random unconfigured host should immediately fail closed without network calls
        $this->validator->validateAndNormalize('https://unconfigured-random-domain-12345.org/video');
    }
}

