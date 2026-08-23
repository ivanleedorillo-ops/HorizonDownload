<?php

namespace App\Services\Security;

use InvalidArgumentException;

class UrlValidator
{
    /**
     * Strict supported platform root domains allowlist.
     */
    protected static array $allowedPlatformDomains = [
        'youtube.com',
        'youtu.be',
        'youtube-nocookie.com',
        'tiktok.com',
        'facebook.com',
        'fb.watch',
        'fb.com',
    ];

    /**
     * Private and reserved IPv4 CIDR blocks to block for SSRF protection.
     */
    protected static array $blockedIpv4Ranges = [
        '0.0.0.0/8',          // Current network
        '10.0.0.0/8',         // Private-Use (RFC 1918)
        '100.64.0.0/10',      // Shared Address Space (RFC 6598 CGNAT)
        '127.0.0.0/8',        // Loopback
        '169.254.0.0/16',     // Link-Local & Cloud Metadata (169.254.169.254)
        '172.16.0.0/12',      // Private-Use (RFC 1918)
        '192.0.0.0/24',       // IETF Protocol Assignments
        '192.0.2.0/24',       // TEST-NET-1
        '192.88.99.0/24',     // 6to4 Relay Anycast
        '192.168.0.0/16',     // Private-Use (RFC 1918)
        '198.18.0.0/15',      // Network Interconnect Device Benchmark
        '198.51.100.0/24',    // TEST-NET-2
        '203.0.113.0/24',     // TEST-NET-3
        '224.0.0.0/4',        // Multicast
        '240.0.0.0/4',        // Reserved for Future Use
        '255.255.255.255/32', // Limited Broadcast
    ];

    /**
     * Validate and normalize a user-supplied URL.
     *
     * @throws InvalidArgumentException
     */
    public function validateAndNormalize(string $rawUrl, bool $enforceAllowlist = false): string
    {
        $url = trim($rawUrl);

        if (empty($url) || strlen($url) > 2048) {
            throw new InvalidArgumentException('Invalid URL length.');
        }

        // Auto-prepend https if missing scheme
        if (!preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*://~', $url)) {
            $url = 'https://' . $url;
        }

        // Validate basic syntax
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Malformed URL syntax.');
        }

        $parsed = parse_url($url);
        if (!$parsed || !isset($parsed['host'])) {
            throw new InvalidArgumentException('Unable to parse URL host.');
        }

        // Reject embedded user credentials
        if (isset($parsed['user']) || isset($parsed['pass'])) {
            throw new InvalidArgumentException('Embedded user credentials in URLs are prohibited.');
        }

        $scheme = strtolower($parsed['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only HTTP and HTTPS URLs are supported.');
        }

        // Enforce strict port validation and reject scheme/port mismatches
        if (isset($parsed['port'])) {
            $port = (int) $parsed['port'];
            if ($scheme === 'http' && $port === 443) {
                throw new InvalidArgumentException('Scheme and port mismatch is prohibited (HTTP on port 443).');
            }
            if ($scheme === 'https' && $port === 80) {
                throw new InvalidArgumentException('Scheme and port mismatch is prohibited (HTTPS on port 80).');
            }
            if (!in_array($port, [80, 443], true)) {
                throw new InvalidArgumentException('Non-standard ports are prohibited.');
            }
        }

        $host = strtolower(rtrim($parsed['host'], '.'));

        // Check for forbidden hostnames, metadata services, and loopbacks
        if ($this->isForbiddenHost($host)) {
            throw new InvalidArgumentException('Access to the requested host is restricted (SSRF protection).');
        }

        // If allowlist enforcement is requested, ensure host matches platform domain
        if ($enforceAllowlist && !$this->isAllowedPlatformHost($host)) {
            throw new InvalidArgumentException('The requested host is not in the approved platform allowlist.');
        }

        // Verify DNS resolution to avoid resolving to private IP space
        $this->verifyPublicDnsResolution($host);

        // Normalize URL (strip tracking components and redundant whitespace)
        return $this->normalizeUrl($parsed, $host);
    }

    /**
     * Verify whether a host matches an approved platform domain (preventing suffix confusion).
     */
    public function isAllowedPlatformHost(string $host): bool
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));

        foreach (self::$allowedPlatformDomains as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the host name directly represents a forbidden target or loopback.
     */
    public function isForbiddenHost(string $host): bool
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));

        $forbiddenKeywords = [
            'localhost',
            '127.0.0.1',
            '0.0.0.0',
            '::1',
            'ip6-localhost',
            'ip6-loopback',
            'instance-data',
            'metadata.google.internal',
            'metadata.aws',
        ];

        if (in_array($host, $forbiddenKeywords, true)) {
            return true;
        }

        // Block suspicious private TLDs / internal suffixes
        $forbiddenSuffixes = ['.local', '.internal', '.lan', '.corp', '.home', '.onion', '.test', '.invalid', '.example'];
        foreach ($forbiddenSuffixes as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the host via DNS and return all validated public candidate IPs.
     * Fails closed if resolution returns no valid address or if any candidate is restricted.
     *
     * @return array<string> Validated public candidate IPs
     * @throws InvalidArgumentException
     */
    public function resolvePublicIpAddresses(string $host): array
    {
        $host = trim($host, '[]');

        // If host is already an IP address
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if ($this->isPrivateOrRestrictedIp($host)) {
                throw new InvalidArgumentException('Direct access to private or reserved IP addresses is prohibited.');
            }
            return [$host];
        }

        // Verify hostname contains valid domain structure
        if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*\.[a-zA-Z]{2,}$/', $host)) {
            throw new InvalidArgumentException('Host name has invalid domain structure.');
        }

        $resolvedIps = [];

        // Resolve IPv4 (A) records
        $aRecords = @dns_get_record($host, DNS_A);
        if (is_array($aRecords)) {
            foreach ($aRecords as $record) {
                if (!empty($record['ip'])) {
                    $resolvedIps[] = $record['ip'];
                }
            }
        }

        // Resolve IPv6 (AAAA) records
        $aaaaRecords = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaaRecords)) {
            foreach ($aaaaRecords as $record) {
                if (!empty($record['ipv6'])) {
                    $resolvedIps[] = $record['ipv6'];
                }
            }
        }

        // Fallback to gethostbynamel if dns_get_record returned empty
        if (empty($resolvedIps)) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $resolvedIps = array_merge($resolvedIps, $fallback);
            }
        }

        // Fail closed if domain resolution returns no IP address
        if (empty($resolvedIps)) {
            throw new InvalidArgumentException('Host resolution failed; domain has no valid public IP address.');
        }

        foreach ($resolvedIps as $ip) {
            if ($this->isPrivateOrRestrictedIp($ip)) {
                throw new InvalidArgumentException('Host resolves to a restricted internal IP address.');
            }
        }

        return array_values(array_unique($resolvedIps));
    }

    /**
     * Resolve the host via DNS and verify that resolved IPs do not fall into private/restricted ranges.
     *
     * @throws InvalidArgumentException
     */
    public function verifyPublicDnsResolution(string $host): void
    {
        $this->resolvePublicIpAddresses($host);
    }

    /**
     * Determine if an IP address belongs to a private, loopback, or reserved network range.
     * Uses binary inet_pton inspection for all IPv6, IPv4-mapped, and IPv4 addresses.
     */
    public function isPrivateOrRestrictedIp(string $ip): bool
    {
        $ip = trim($ip);

        // IPv6 Binary Inspection
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $binary = inet_pton($ip);
            if ($binary === false || strlen($binary) !== 16) {
                return true; // Fail closed on malformed binary
            }

            // Check for IPv4-mapped IPv6 address (::ffff:0:0/96)
            // First 10 bytes: \x00, bytes 11-12: \xFF\xFF
            $ipv4MappedPrefix = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF";
            if (substr($binary, 0, 12) === $ipv4MappedPrefix) {
                $ipv4Binary = substr($binary, 12, 4);
                $ipv4String = inet_ntop($ipv4Binary);
                if ($ipv4String === false) {
                    return true;
                }
                return $this->isPrivateOrRestrictedIp($ipv4String);
            }

            // Check for IPv4-compatible IPv6 address (::0:0/96)
            $ipv4CompatPrefix = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
            if (substr($binary, 0, 12) === $ipv4CompatPrefix) {
                $ipv4Binary = substr($binary, 12, 4);
                if ($ipv4Binary === "\x00\x00\x00\x01" || $ipv4Binary === "\x00\x00\x00\x00") {
                    return true; // Loopback ::1 or unspecified ::
                }
                $ipv4String = inet_ntop($ipv4Binary);
                if ($ipv4String !== false) {
                    return $this->isPrivateOrRestrictedIp($ipv4String);
                }
            }

            // Loopback ::1 or Unspecified ::
            if ($binary === str_repeat("\x00", 15) . "\x01" || $binary === str_repeat("\x00", 16)) {
                return true;
            }

            $b0 = ord($binary[0]);
            $b1 = ord($binary[1]);

            // Link-local: fe80::/10 (First byte: 0xFE, second byte top 2 bits: 0x80 to 0xBF)
            if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) {
                return true;
            }

            // Unique Local Address (ULA): fc00::/7 (First byte: 0xFC or 0xFD)
            if (($b0 & 0xFE) === 0xFC) {
                return true;
            }

            // Discard prefix: 100::/64
            if ($b0 === 0x01 && $b1 === 0x00 && ord($binary[2]) === 0x00 && ord($binary[3]) === 0x00) {
                return true;
            }

            // Documentation prefix: 2001:db8::/32
            if ($b0 === 0x20 && $b1 === 0x01 && ord($binary[2]) === 0x0D && ord($binary[3]) === 0xB8) {
                return true;
            }

            return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        // IPv4 Check
        $long = ip2long($ip);
        if ($long === false) {
            return true;
        }

        foreach (self::$blockedIpv4Ranges as $cidr) {
            [$subnet, $mask] = explode('/', $cidr);
            $subnetLong = ip2long($subnet);
            $maskInt = ~((1 << (32 - (int) $mask)) - 1);

            if (($long & $maskInt) === ($subnetLong & $maskInt)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rebuild a clean, canonical URL string.
     */
    protected function normalizeUrl(array $parsed, ?string $normalizedHost = null): string
    {
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $normalizedHost ?? strtolower($parsed['host'] ?? '');
        $path = $parsed['path'] ?? '/';
        $query = isset($parsed['query']) ? '?' . $this->cleanQueryString($parsed['query']) : '';

        // Ensure single leading slash on path
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        return "{$scheme}://{$host}{$path}" . ($query === '?' ? '' : $query);
    }

    /**
     * Filter out tracking parameters like utm_*, fbclid, igshid, etc.
     */
    protected function cleanQueryString(string $queryString): string
    {
        parse_str($queryString, $params);

        $trackingParams = [
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
            'fbclid', 'gclid', 'msclkid', 'igshid', '_ga', 'mc_cid', 'mc_eid'
        ];

        foreach ($trackingParams as $key) {
            unset($params[$key]);
        }

        return http_build_query($params);
    }
}
