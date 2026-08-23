<?php

namespace Tests\Unit;

use App\Services\Security\CurlResolveHelper;
use App\Services\Security\LogSanitizer;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\TestableSafeRedirectResolver;
use Tests\Support\TestableUrlValidator;
use Tests\TestCase;

class RedirectAwareSsrfTest extends TestCase
{
    protected TestableUrlValidator $validator;
    protected TestableSafeRedirectResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new TestableUrlValidator();
        $this->resolver = new TestableSafeRedirectResolver($this->validator);
    }

    public function test_hostname_suffix_confusion_is_blocked(): void
    {
        $this->assertFalse($this->validator->isAllowedPlatformHost('evilyoutube.com'));
        $this->assertFalse($this->validator->isAllowedPlatformHost('youtube.com.evil.test'));
        $this->assertFalse($this->validator->isAllowedPlatformHost('notyoutube.com'));
        $this->assertFalse($this->validator->isAllowedPlatformHost('tiktok.com.attacker.com'));
        $this->assertFalse($this->validator->isAllowedPlatformHost('fakefacebook.com'));

        $this->assertTrue($this->validator->isAllowedPlatformHost('youtube.com'));
        $this->assertTrue($this->validator->isAllowedPlatformHost('www.youtube.com'));
        $this->assertTrue($this->validator->isAllowedPlatformHost('m.youtube.com'));
        $this->assertTrue($this->validator->isAllowedPlatformHost('youtu.be'));
        $this->assertTrue($this->validator->isAllowedPlatformHost('tiktok.com'));
        $this->assertTrue($this->validator->isAllowedPlatformHost('facebook.com'));
    }

    public function test_ipv4_mapped_ipv6_private_targets_are_blocked(): void
    {
        // Dotted decimal mapped addresses
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:127.0.0.1'));
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:10.0.0.1'));
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:192.168.1.1'));
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:169.254.169.254'));
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:172.16.0.1'));

        // Hexadecimal format mapped addresses
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:7f00:1'));     // 127.0.0.1
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:a00:1'));      // 10.0.0.1
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:ac10:1'));     // 172.16.0.1
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:c0a8:101'));   // 192.168.1.1
        $this->assertTrue($this->validator->isPrivateOrRestrictedIp('::ffff:a9fe:a9fe'));  // 169.254.169.254

        // Public mapped IP
        $this->assertFalse($this->validator->isPrivateOrRestrictedIp('::ffff:142.250.190.46'));
    }

    public function test_embedded_credentials_are_blocked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Embedded user credentials in URLs are prohibited');

        $this->validator->validateAndNormalize('https://admin:secret@www.youtube.com/watch?v=123');
    }

    public function test_non_standard_ports_are_blocked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Non-standard ports are prohibited');

        $this->validator->validateAndNormalize('https://www.youtube.com:8443/watch?v=123');
    }

    public function test_scheme_and_port_mismatches_are_blocked(): void
    {
        try {
            $this->validator->validateAndNormalize('http://www.youtube.com:443/watch?v=123');
            $this->fail('Expected InvalidArgumentException for HTTP on port 443');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Scheme and port mismatch is prohibited', $e->getMessage());
        }

        try {
            $this->validator->validateAndNormalize('https://www.youtube.com:80/watch?v=123');
            $this->fail('Expected InvalidArgumentException for HTTPS on port 80');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Scheme and port mismatch is prohibited', $e->getMessage());
        }
    }

    public function test_failed_dns_resolution_fails_closed(): void
    {
        $this->validator->customDnsMap = [
            'unresolvable-public-domain-999.com' => [],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Host resolution failed');

        $this->validator->validateAndNormalize('https://unresolvable-public-domain-999.com/video');
    }

    public function test_curl_resolve_helper_formats_ipv4_and_ipv6_correctly(): void
    {
        // IPv4 format: host:port:address
        $this->assertSame(
            'youtube.com:443:142.250.190.46',
            CurlResolveHelper::formatResolveEntry('youtube.com', 443, '142.250.190.46')
        );

        // IPv6 format: host:port:[address]
        $this->assertSame(
            'youtube.com:443:[2606:2800:220:1:248:1893:25c8:1946]',
            CurlResolveHelper::formatResolveEntry('youtube.com', 443, '2606:2800:220:1:248:1893:25c8:1946')
        );

        // Pre-bracketed IPv6
        $this->assertSame(
            'youtube.com:443:[2606:2800:220:1:248:1893:25c8:1946]',
            CurlResolveHelper::formatResolveEntry('youtube.com', 443, '[2606:2800:220:1:248:1893:25c8:1946]')
        );

        // Invalid IP fails
        $this->expectException(InvalidArgumentException::class);
        CurlResolveHelper::formatResolveEntry('youtube.com', 443, 'invalid-ip-string');
    }

    public function test_redirect_to_private_ipv4_is_blocked(): void
    {
        $this->validator->customDnsMap = [
            'redirect-internal.example.com' => ['10.0.0.5'],
        ];

        $this->resolver->mockRedirects = [
            'https://www.youtube.com/watch?v=initial' => 'https://redirect-internal.example.com/target',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('restricted internal IP address');

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=initial', 5, false);
    }

    public function test_redirect_to_ipv6_unique_local_or_link_local_is_blocked(): void
    {
        $this->validator->customDnsMap = [
            'redirect-ula.example.com' => ['fd00::1'],
        ];

        $this->resolver->mockRedirects = [
            'https://www.youtube.com/watch?v=initial' => 'https://redirect-ula.example.com/target',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('restricted internal IP address');

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=initial', 5, false);
    }


    public function test_redirect_to_cloud_metadata_is_blocked(): void
    {
        $this->resolver->mockRedirects = [
            'https://www.youtube.com/watch?v=initial' => 'http://169.254.169.254/latest/meta-data/',
        ];

        $this->expectException(InvalidArgumentException::class);

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=initial');
    }

    public function test_redirect_to_unapproved_public_hostname_is_blocked_when_allowlist_enforced(): void
    {
        $this->validator->customDnsMap = [
            'unapproved-target.example.com' => ['93.184.216.34'],
        ];

        $this->resolver->mockRedirects = [
            'https://www.youtube.com/watch?v=initial' => 'https://unapproved-target.example.com/video',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('approved platform allowlist');

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=initial', 5, true);
    }

    public function test_redirect_response_missing_location_fails_closed(): void
    {
        $this->resolver->mockRedirects = [
            'https://www.youtube.com/watch?v=initial' => '',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Redirect response missing Location header');

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=initial');
    }

    public function test_network_and_probe_failures_fail_closed(): void
    {
        $this->resolver->mockNetworkFailures = [
            'https://www.youtube.com/watch?v=broken' => true,
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Safe HTTP probe failed');

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=broken');
    }

    public function test_redirect_loop_is_blocked(): void
    {
        $this->resolver->mockRedirects = [
            'https://www.youtube.com/watch?v=hop1' => 'https://www.youtube.com/watch?v=hop2',
            'https://www.youtube.com/watch?v=hop2' => 'https://www.youtube.com/watch?v=hop1',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Redirect loop detected');

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=hop1');
    }

    public function test_excessive_redirects_are_blocked(): void
    {
        $this->resolver->mockRedirects = [
            'https://www.youtube.com/watch?v=1' => 'https://www.youtube.com/watch?v=2',
            'https://www.youtube.com/watch?v=2' => 'https://www.youtube.com/watch?v=3',
            'https://www.youtube.com/watch?v=3' => 'https://www.youtube.com/watch?v=4',
            'https://www.youtube.com/watch?v=4' => 'https://www.youtube.com/watch?v=5',
            'https://www.youtube.com/watch?v=5' => 'https://www.youtube.com/watch?v=6',
            'https://www.youtube.com/watch?v=6' => 'https://www.youtube.com/watch?v=7',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Maximum redirect limit of 3 exceeded');

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=1', 3);
    }

    public function test_rfc3986_relative_reference_resolution(): void
    {
        $baseUrl = 'https://www.youtube.com/watch/feed?v=123';

        // Root-relative
        $this->assertSame('https://www.youtube.com/new-path', $this->resolver->resolveRelativeUrl($baseUrl, '/new-path'));

        // Query-only
        $this->assertSame('https://www.youtube.com/watch/feed?new_query=1', $this->resolver->resolveRelativeUrl($baseUrl, '?new_query=1'));

        // Fragment-only
        $this->assertSame('https://www.youtube.com/watch/feed?v=123#t=30', $this->resolver->resolveRelativeUrl($baseUrl, '#t=30'));

        // Dot-segment path
        $this->assertSame('https://www.youtube.com/other', $this->resolver->resolveRelativeUrl($baseUrl, '../other'));

        // Protocol-relative
        $this->assertSame('https://www.youtube.com/proto', $this->resolver->resolveRelativeUrl($baseUrl, '//www.youtube.com/proto'));
    }

    public function test_protocol_downgrade_is_blocked(): void
    {
        $this->resolver->mockRedirects = [
            'https://www.youtube.com/watch?v=secure' => 'http://www.youtube.com/watch?v=insecure',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Insecure protocol downgrade from HTTPS to HTTP is prohibited');

        $this->resolver->resolveFinalUrl('https://www.youtube.com/watch?v=secure');
    }

    public function test_stream_download_status_contract(): void
    {
        $tempDir = storage_path('framework/testing/test_status_contract_' . uniqid());
        File::makeDirectory($tempDir, 0755, true);
        $destination = $tempDir . '/test_stream.mp4';

        try {
            // 200 success
            $this->resolver->mockStatusCodes['https://www.youtube.com/stream/200'] = 200;
            $this->assertTrue($this->resolver->downloadStreamToFile('https://www.youtube.com/stream/200', $destination));
            $this->assertFileExists($destination);
            @unlink($destination);

            // 206 success
            $this->resolver->mockStatusCodes['https://www.youtube.com/stream/206'] = 206;
            $this->assertTrue($this->resolver->downloadStreamToFile('https://www.youtube.com/stream/206', $destination));
            $this->assertFileExists($destination);
            @unlink($destination);

            // 204 No Content failure & cleanup
            $this->resolver->mockStatusCodes['https://www.youtube.com/stream/204'] = 204;
            try {
                $this->resolver->downloadStreamToFile('https://www.youtube.com/stream/204', $destination);
                $this->fail('Expected RuntimeException on HTTP 204');
            } catch (RuntimeException $e) {
                $this->assertFileDoesNotExist($destination);
            }

            // 300 Multiple Choices failure & cleanup
            $this->resolver->mockStatusCodes['https://www.youtube.com/stream/300'] = 300;
            try {
                $this->resolver->downloadStreamToFile('https://www.youtube.com/stream/300', $destination);
                $this->fail('Expected RuntimeException on HTTP 300');
            } catch (RuntimeException $e) {
                $this->assertFileDoesNotExist($destination);
            }

            // 304 Not Modified failure & cleanup
            $this->resolver->mockStatusCodes['https://www.youtube.com/stream/304'] = 304;
            try {
                $this->resolver->downloadStreamToFile('https://www.youtube.com/stream/304', $destination);
                $this->fail('Expected RuntimeException on HTTP 304');
            } catch (RuntimeException $e) {
                $this->assertFileDoesNotExist($destination);
            }

            // 404 Not Found failure & cleanup
            $this->resolver->mockStatusCodes['https://www.youtube.com/stream/404'] = 404;
            try {
                $this->resolver->downloadStreamToFile('https://www.youtube.com/stream/404', $destination);
                $this->fail('Expected RuntimeException on HTTP 404');
            } catch (RuntimeException $e) {
                $this->assertFileDoesNotExist($destination);
            }

            // 500 Server Error failure & cleanup
            $this->resolver->mockStatusCodes['https://www.youtube.com/stream/500'] = 500;
            try {
                $this->resolver->downloadStreamToFile('https://www.youtube.com/stream/500', $destination);
                $this->fail('Expected RuntimeException on HTTP 500');
            } catch (RuntimeException $e) {
                $this->assertFileDoesNotExist($destination);
            }

            // Status 0 / network failure & cleanup
            $this->resolver->mockNetworkFailures['https://www.youtube.com/stream/broken'] = true;
            try {
                $this->resolver->downloadStreamToFile('https://www.youtube.com/stream/broken', $destination);
                $this->fail('Expected RuntimeException on network failure');
            } catch (RuntimeException $e) {
                $this->assertFileDoesNotExist($destination);
            }
        } finally {
            File::deleteDirectory($tempDir);
        }
    }

    public function test_log_sanitizer_redacts_sensitive_urls_and_bearer_capabilities(): void
    {
        $sensitiveMessage = 'Error connecting to https://googlevideo.com/videoplayback?expire=1724450000&sig=abc123secret&token=tok456bearer Authorization: Bearer secret_bearer_token';
        $sanitized = LogSanitizer::sanitizeMessage($sensitiveMessage);

        $this->assertStringNotContainsString('https://googlevideo.com', $sanitized);
        $this->assertStringNotContainsString('abc123secret', $sanitized);
        $this->assertStringNotContainsString('tok456bearer', $sanitized);
        $this->assertStringNotContainsString('secret_bearer_token', $sanitized);

        $context = [
            'taskId' => 'task_secret_capability_123',
            'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'analysisId' => 'an_0123456789abcdef0123456789abcdef',
            'selectionId' => 'sel_0123456789abcdef01234567',
            'error' => 'Process failed on https://example.com/video?token=secret123',
        ];

        $sanitizedContext = LogSanitizer::sanitizeContext($context);

        $this->assertArrayHasKey('taskId_hash', $sanitizedContext);
        $this->assertArrayHasKey('url_hash', $sanitizedContext);
        $this->assertArrayHasKey('analysisId_hash', $sanitizedContext);
        $this->assertArrayHasKey('selectionId_hash', $sanitizedContext);

        $this->assertStringNotContainsString('task_secret_capability_123', json_encode($sanitizedContext));
        $this->assertStringNotContainsString('https://www.youtube.com', json_encode($sanitizedContext));
        $this->assertStringNotContainsString('an_0123456789abcdef', json_encode($sanitizedContext));
        $this->assertStringNotContainsString('secret123', json_encode($sanitizedContext));
    }

    public function test_log_sanitizer_redacts_base64_bearer_basic_digest_and_proxy_auth(): void
    {
        $messages = [
            'Authorization: Bearer abc+def/ghi==' => ['abc+def/ghi=='],
            'Authorization: Basic dXNlcjpwYXNz' => ['dXNlcjpwYXNz'],
            'Authorization: Digest username="admin", realm="test"' => ['admin', 'realm'],
            'Proxy-Authorization: Basic abc123xyz==' => ['abc123xyz=='],
            'Proxy-Authorization: Bearer my+proxy/token==' => ['my+proxy/token=='],
            'Bearer tokenWith+Plus/Slash=Equals' => ['tokenWith+Plus/Slash=Equals'],
            'Basic credential+String/123==' => ['credential+String/123=='],
            'Digest uri="/dir/index.html", qop=auth' => ['/dir/index.html'],
        ];

        foreach ($messages as $raw => $forbiddenSubstrings) {
            $sanitized = LogSanitizer::sanitizeMessage($raw);
            foreach ($forbiddenSubstrings as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $sanitized, "Failed redacting '{$forbidden}' from '{$raw}'");
            }
        }
    }

    public function test_log_sanitizer_redacts_cookies_and_query_signatures(): void
    {
        $message = 'Header dump: Cookie: laravel_session=supersecret123; tracking=xyz Set-Cookie: session=anothersecret; Secure; HttpOnly token=abc+def/ghi== X-Amz-Signature=sigSecret999 sig=xyz+123/456== expires=1724450000 key=apiKeySecret777';
        $sanitized = LogSanitizer::sanitizeMessage($message);

        $this->assertStringNotContainsString('supersecret123', $sanitized);
        $this->assertStringNotContainsString('anothersecret', $sanitized);
        $this->assertStringNotContainsString('abc+def/ghi==', $sanitized);
        $this->assertStringNotContainsString('sigSecret999', $sanitized);
        $this->assertStringNotContainsString('xyz+123/456==', $sanitized);
        $this->assertStringNotContainsString('1724450000', $sanitized);
        $this->assertStringNotContainsString('apiKeySecret777', $sanitized);
    }

    public function test_log_sanitizer_hashes_job_id_and_defensively_sanitizes_arbitrary_context_keys(): void
    {
        $context = [
            'jobId' => 'job_capability_camel_123',
            'job_id' => 'job_capability_snake_456',
            'task_id' => 'task_capability_snake_789',
            'random_unexpected_key' => 'https://external-cdn.example.com/stream.mp4?token=abc+def/ghi==',
            'custom_detail' => 'Failed communicating with backend Authorization: Bearer secret+bearer/token==',
            'exit_code' => 0,
            'filesize' => 1048576,
            'platform' => 'youtube',
            'url_hash' => 'existing_sha256_hash_12345',
            'job_id_hash' => 'existing_job_hash_67890',
        ];

        $sanitized = LogSanitizer::sanitizeContext($context);

        // Capability hashing assertions
        $this->assertArrayHasKey('jobId_hash', $sanitized);
        $this->assertArrayHasKey('job_id_hash', $sanitized);
        $this->assertArrayHasKey('task_id_hash', $sanitized);
        $this->assertStringNotContainsString('job_capability_camel_123', json_encode($sanitized));
        $this->assertStringNotContainsString('job_capability_snake_456', json_encode($sanitized));
        $this->assertStringNotContainsString('task_capability_snake_789', json_encode($sanitized));

        // Defensive sanitization of unrecognized context keys
        $this->assertStringNotContainsString('https://external-cdn.example.com', $sanitized['random_unexpected_key']);
        $this->assertStringNotContainsString('abc+def/ghi==', $sanitized['random_unexpected_key']);
        $this->assertStringNotContainsString('secret+bearer/token==', $sanitized['custom_detail']);

        // Benign diagnostic fields preserved
        $this->assertSame(0, $sanitized['exit_code']);
        $this->assertSame(1048576, $sanitized['filesize']);
        $this->assertSame('youtube', $sanitized['platform']);

        // Pre-existing hashes not rehashed
        $this->assertSame('existing_sha256_hash_12345', $sanitized['url_hash']);
        $this->assertSame('existing_job_hash_67890', $sanitized['job_id_hash']);
    }
}

