<?php

namespace App\Services\Security;

use InvalidArgumentException;
use RuntimeException;

class SafeRedirectResolver
{
    public function __construct(
        protected UrlValidator $urlValidator
    ) {}

    /**
     * Resolve a supported platform URL by strictly following redirects with allowlist enforcement
     * on every hop, DNS pinning, and TLS verification.
     *
     * @throws InvalidArgumentException|RuntimeException
     */
    public function resolvePlatformUrl(string $initialUrl, ?int $maxRedirects = null): string
    {
        return $this->resolveFinalUrl($initialUrl, $maxRedirects, true);
    }

    /**
     * Safely resolve a URL by manually following HTTP redirects, validating every hop,
     * and pinning verified IP addresses to prevent DNS rebinding.
     *
     * @param string $initialUrl
     * @param int|null $maxRedirects
     * @param bool $enforceAllowlist Default is true for safety
     * @return string The final validated URL
     *
     * @throws InvalidArgumentException|RuntimeException
     */
    public function resolveFinalUrl(
        string $initialUrl,
        ?int $maxRedirects = null,
        bool $enforceAllowlist = true
    ): string {
        $rawLimit = $maxRedirects ?? (int) config('media.max_redirect_limit', 5);
        $limit = max(1, min(10, $rawLimit));

        $currentUrl = $this->urlValidator->validateAndNormalize($initialUrl, $enforceAllowlist);
        $visited = [$currentUrl => true];
        $redirectCount = 0;

        while ($redirectCount < $limit) {
            $probe = $this->executeSafeProbe($currentUrl);

            if ($probe['is_redirect']) {
                $location = $probe['location'];
                if ($location === null || trim($location) === '') {
                    throw new RuntimeException('Redirect response missing Location header.');
                }

                $resolvedNextUrl = $this->resolveRelativeUrl($currentUrl, $location);

                // Protocol downgrade check: Cannot go from HTTPS to HTTP
                $currentScheme = parse_url($currentUrl, PHP_URL_SCHEME);
                $nextScheme = parse_url($resolvedNextUrl, PHP_URL_SCHEME);
                if (strtolower((string) $currentScheme) === 'https' && strtolower((string) $nextScheme) === 'http') {
                    throw new InvalidArgumentException('Insecure protocol downgrade from HTTPS to HTTP is prohibited during redirect.');
                }

                // Validate the target hop strictly
                $normalizedNextUrl = $this->urlValidator->validateAndNormalize($resolvedNextUrl, $enforceAllowlist);

                // Loop detection
                if (isset($visited[$normalizedNextUrl])) {
                    throw new InvalidArgumentException('Redirect loop detected.');
                }

                $visited[$normalizedNextUrl] = true;
                $currentUrl = $normalizedNextUrl;
                $redirectCount++;
                continue;
            }

            // Not a redirect — final destination reached
            return $currentUrl;
        }

        // Check if there is still another redirect pending
        $probe = $this->executeSafeProbe($currentUrl);
        if ($probe['is_redirect']) {
            throw new InvalidArgumentException("Maximum redirect limit of {$limit} exceeded.");
        }

        return $currentUrl;
    }

    /**
     * Safely download an outbound media stream directly to a file destination with DNS pinning
     * and hop-by-hop redirect verification (eliminating CURLOPT_FOLLOWLOCATION).
     *
     * Only HTTP 200 and 206 are considered successful deliveries.
     * All other statuses (204, 300, 304, 4xx, 5xx, 0) fail closed and clean up destination file.
     *
     * @throws InvalidArgumentException|RuntimeException
     */
    public function downloadStreamToFile(
        string $streamUrl,
        string $destinationPath,
        ?int $maxRedirects = null,
        int $timeout = 90,
        ?callable $progressCallback = null
    ): bool {
        $rawLimit = $maxRedirects ?? (int) config('media.max_redirect_limit', 5);
        $limit = max(1, min(10, $rawLimit));

        $currentUrl = $this->urlValidator->validateAndNormalize($streamUrl, false);
        $visited = [$currentUrl => true];
        $redirectCount = 0;

        while ($redirectCount <= $limit) {
            $parsed = parse_url($currentUrl);
            $host = $parsed['host'] ?? '';
            $scheme = strtolower($parsed['scheme'] ?? 'https');
            $port = isset($parsed['port']) ? (int) $parsed['port'] : ($scheme === 'https' ? 443 : 80);

            $publicIps = $this->urlValidator->resolvePublicIpAddresses($host);
            $pinnedIp = $publicIps[0];

            $fp = fopen($destinationPath, 'wb');
            if ($fp === false) {
                throw new RuntimeException('Failed to open stream destination file for writing.');
            }

            $ch = curl_init($currentUrl);
            if ($ch === false) {
                fclose($fp);
                @unlink($destinationPath);
                throw new RuntimeException('Failed to initialize cURL handle.');
            }

            $abortException = null;
            $aborted = false;

            try {
                // Pin DNS to verified IP address using CurlResolveHelper (supporting IPv4 and bracketed IPv6)
                $resolveEntry = CurlResolveHelper::formatResolveEntry($host, $port, $pinnedIp);
                curl_setopt($ch, CURLOPT_RESOLVE, [$resolveEntry]);
                curl_setopt($ch, CURLOPT_FILE, $fp);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false); // Strict manual redirect handling
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
                curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
                curl_setopt($ch, CURLOPT_USERAGENT, 'HorizonDownload/2.0');

                if ($progressCallback !== null) {
                    curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                    curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function ($ch, $dlTotal, $dlNow, $ulTotal, $ulNow) use ($progressCallback, &$abortException, &$aborted) {
                        try {
                            $abort = $progressCallback((int) $dlTotal, (int) $dlNow);
                            if ($abort) {
                                $aborted = true;
                                return 1;
                            }
                        } catch (\Throwable $e) {
                            $abortException = $e;
                            $aborted = true;
                            return 1;
                        }
                        return 0;
                    });
                }

                $headers = [];
                curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $headerLine) use (&$headers) {
                    $len = strlen($headerLine);
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return $len;
                });

                $success = curl_exec($ch);
                $errno = curl_errno($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            } finally {
                if ($ch !== false) {
                    curl_close($ch);
                }
                if ($fp !== false && is_resource($fp)) {
                    fclose($fp);
                }
            }

            if ($aborted || $abortException !== null) {
                @unlink($destinationPath);
                if ($abortException !== null) {
                    throw $abortException;
                }
                throw new RuntimeException('Media stream transfer aborted by progress callback.');
            }

            if (!$success || $errno !== 0 || $httpCode === 0) {
                @unlink($destinationPath);
                throw new RuntimeException('Media stream transfer failed due to network or connection error.');
            }

            // Explicitly handle supported redirects
            if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
                @unlink($destinationPath); // Clean up partial redirect response body

                if ($redirectCount >= $limit) {
                    throw new InvalidArgumentException("Maximum redirect limit of {$limit} exceeded.");
                }

                $location = $headers['location'] ?? null;
                if ($location === null || trim($location) === '') {
                    throw new RuntimeException('Redirect response missing Location header.');
                }

                $resolvedNextUrl = $this->resolveRelativeUrl($currentUrl, $location);

                $currentScheme = parse_url($currentUrl, PHP_URL_SCHEME);
                $nextScheme = parse_url($resolvedNextUrl, PHP_URL_SCHEME);
                if (strtolower((string) $currentScheme) === 'https' && strtolower((string) $nextScheme) === 'http') {
                    throw new InvalidArgumentException('Insecure protocol downgrade from HTTPS to HTTP is prohibited during redirect.');
                }

                $normalizedNextUrl = $this->urlValidator->validateAndNormalize($resolvedNextUrl, false);

                if (isset($visited[$normalizedNextUrl])) {
                    throw new InvalidArgumentException('Redirect loop detected.');
                }

                $visited[$normalizedNextUrl] = true;
                $currentUrl = $normalizedNextUrl;
                $redirectCount++;
                continue;
            }

            // Only HTTP 200 OK and 206 Partial Content represent successful media transfers
            if ($httpCode === 200 || $httpCode === 206) {
                return true;
            }

            // All other status codes (204, 300, 304, 4xx, 5xx) fail closed
            @unlink($destinationPath);
            throw new RuntimeException("Upstream media stream returned HTTP status {$httpCode}.");
        }

        @unlink($destinationPath);
        throw new InvalidArgumentException("Maximum redirect limit of {$limit} exceeded.");
    }

    /**

     * Perform a lightweight HTTP probe with DNS pinning to safely inspect headers without executing unverified redirects.
     *
     * @return array{is_redirect: bool, location: ?string, status_code: int}
     * @throws RuntimeException
     */
    protected function executeSafeProbe(string $url): array
    {
        $parsed = parse_url($url);
        $host = $parsed['host'] ?? '';
        $scheme = strtolower($parsed['scheme'] ?? 'https');
        $port = isset($parsed['port']) ? (int) $parsed['port'] : ($scheme === 'https' ? 443 : 80);

        $publicIps = $this->urlValidator->resolvePublicIpAddresses($host);
        $pinnedIp = $publicIps[0];

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL handle for safe probe.');
        }

        $resolveEntry = CurlResolveHelper::formatResolveEntry($host, $port, $pinnedIp);
        curl_setopt($ch, CURLOPT_RESOLVE, [$resolveEntry]);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_USERAGENT, 'HorizonDownload/2.0');

        $headers = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $headerLine) use (&$headers) {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $len;
        });

        $res = curl_exec($ch);
        $errno = curl_errno($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $res === false || $httpCode === 0) {
            throw new RuntimeException('Safe HTTP probe failed due to connection, DNS, or TLS error.');
        }

        // Supported redirect status codes
        if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
            $location = $headers['location'] ?? null;
            if ($location === null || trim($location) === '') {
                throw new RuntimeException('Redirect response missing Location header.');
            }

            return [
                'is_redirect' => true,
                'location' => $location,
                'status_code' => $httpCode,
            ];
        }

        // Unsupported 3xx redirect status codes
        if ($httpCode >= 300 && $httpCode < 400) {
            throw new RuntimeException("Unsupported redirect status code {$httpCode} during safe probe.");
        }

        return [
            'is_redirect' => false,
            'location' => null,
            'status_code' => $httpCode,
        ];
    }

    /**
     * RFC 3986 compliant relative reference resolution against base URL.
     * Accurately resolves query-only, fragment, dot-segments, root-relative, path-relative, and protocol-relative targets.
     */
    public function resolveRelativeUrl(string $baseUrl, string $relative): string
    {
        $relative = trim($relative);

        // Absolute URI with scheme
        if (preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*://~', $relative)) {
            return $relative;
        }

        $base = parse_url($baseUrl);
        $scheme = $base['scheme'] ?? 'https';
        $host = $base['host'] ?? '';
        $port = isset($base['port']) ? ':' . $base['port'] : '';

        // Protocol-relative (//example.com/path)
        if (str_starts_with($relative, '//')) {
            return "{$scheme}:{$relative}";
        }

        // Query-only (?key=val)
        if (str_starts_with($relative, '?')) {
            $basePath = $base['path'] ?? '/';
            return "{$scheme}://{$host}{$port}{$basePath}{$relative}";
        }

        // Fragment-only (#section)
        if (str_starts_with($relative, '#')) {
            $basePath = $base['path'] ?? '/';
            $baseQuery = isset($base['query']) ? '?' . $base['query'] : '';
            return "{$scheme}://{$host}{$port}{$basePath}{$baseQuery}{$relative}";
        }

        // Extract relative query and fragment if present
        $relParts = explode('#', $relative, 2);
        $fragment = isset($relParts[1]) ? '#' . $relParts[1] : '';
        $pathAndQuery = explode('?', $relParts[0], 2);
        $relPath = $pathAndQuery[0];
        $query = isset($pathAndQuery[1]) ? '?' . $pathAndQuery[1] : '';

        // Root-relative (/path)
        if (str_starts_with($relPath, '/')) {
            $normalizedPath = $this->removeDotSegments($relPath);
            return "{$scheme}://{$host}{$port}{$normalizedPath}{$query}{$fragment}";
        }

        // Path-relative (sub/path or ../path)
        $basePath = $base['path'] ?? '/';
        $baseDir = rtrim(dirname($basePath), '/\\');
        $mergedPath = ($baseDir === '' ? '' : $baseDir) . '/' . $relPath;
        $normalizedPath = $this->removeDotSegments($mergedPath);

        return "{$scheme}://{$host}{$port}{$normalizedPath}{$query}{$fragment}";
    }

    /**
     * RFC 3986 section 5.2.4: Remove dot segments from path.
     */
    protected function removeDotSegments(string $path): string
    {
        $segments = explode('/', $path);
        $output = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($output);
            } else {
                $output[] = $segment;
            }
        }

        $result = '/' . implode('/', $output);
        if (str_ends_with($path, '/') && !str_ends_with($result, '/')) {
            $result .= '/';
        }

        return $result;
    }
}
