<?php

namespace Tests\Support;

use App\Services\Security\SafeRedirectResolver;
use RuntimeException;

/**
 * Testable subclass of SafeRedirectResolver that simulates redirect hops, network failures,
 * and media stream writes deterministically without making live network requests.
 */
class TestableSafeRedirectResolver extends SafeRedirectResolver
{
    /** @var array<string, string|null> Map of [source_url => redirect_target_url_or_null] */
    public array $mockRedirects = [];

    /** @var array<string, int> Map of [url => http_status_code] */
    public array $mockStatusCodes = [];

    /** @var array<string, bool> Map of [url => should_fail] */
    public array $mockNetworkFailures = [];

    public int $probeInvocationCount = 0;

    protected function executeSafeProbe(string $url): array
    {
        $this->probeInvocationCount++;

        if (isset($this->mockNetworkFailures[$url]) && $this->mockNetworkFailures[$url]) {
            throw new RuntimeException('Safe HTTP probe failed due to connection, DNS, or TLS error.');
        }

        // Validate that DNS resolution succeeds for this hop (fails closed if restricted/unmapped)
        $parsed = parse_url($url);
        $host = $parsed['host'] ?? '';
        $this->urlValidator->resolvePublicIpAddresses($host);

        if (array_key_exists($url, $this->mockRedirects)) {
            $target = $this->mockRedirects[$url];
            $statusCode = $this->mockStatusCodes[$url] ?? 302;
            return [
                'is_redirect' => true,
                'location' => $target,
                'status_code' => $statusCode,
            ];
        }

        $statusCode = $this->mockStatusCodes[$url] ?? 200;
        return [
            'is_redirect' => false,
            'location' => null,
            'status_code' => $statusCode,
        ];
    }

    public function downloadStreamToFile(
        string $streamUrl,
        string $destinationPath,
        ?int $maxRedirects = null,
        int $timeout = 90,
        ?callable $progressCallback = null
    ): bool {
        if ($progressCallback !== null) {
            $abort = $progressCallback(1000, 100);
            if ($abort) {
                @unlink($destinationPath);
                throw new RuntimeException('Media stream transfer aborted by progress callback.');
            }
        }

        if (isset($this->mockNetworkFailures[$streamUrl]) && $this->mockNetworkFailures[$streamUrl]) {
            @unlink($destinationPath);
            throw new RuntimeException('Media stream transfer failed due to network or connection error.');
        }

        // Resolve final URL safely through mock redirect mechanism (which enforces DNS and redirect policies)
        $finalUrl = $this->resolveFinalUrl($streamUrl, $maxRedirects, false);

        if (isset($this->mockNetworkFailures[$finalUrl]) && $this->mockNetworkFailures[$finalUrl]) {
            @unlink($destinationPath);
            throw new RuntimeException('Media stream transfer failed due to network or connection error.');
        }

        $statusCode = $this->mockStatusCodes[$finalUrl] ?? 200;
        if ($statusCode !== 200 && $statusCode !== 206) {
            @unlink($destinationPath);
            throw new RuntimeException("Upstream media stream returned HTTP status {$statusCode}.");
        }

        // Write synthetic stream bytes to destination path for test assertions
        file_put_contents($destinationPath, str_repeat('A', 16384));
        return true;
    }

}
