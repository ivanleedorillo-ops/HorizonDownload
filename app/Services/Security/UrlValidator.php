<?php

namespace App\Services\Security;

use InvalidArgumentException;

class UrlValidator
{
    /**
     * Private and reserved IPv4 CIDR blocks to block for SSRF protection.
     */
    protected static array $blockedIpv4Ranges = [
        '0.0.0.0/8',          // Current network
        '10.0.0.0/8',         // Private-Use (RFC 1918)
        '100.64.0.0/10',      // Shared Address Space (RFC 6598)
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
    public function validateAndNormalize(string $rawUrl): string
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

        $scheme = strtolower($parsed['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only HTTP and HTTPS URLs are supported.');
        }

        $host = strtolower($parsed['host']);

        // Check for forbidden hostnames and loopbacks
        if ($this->isForbiddenHost($host)) {
            throw new InvalidArgumentException('Access to the requested host is restricted (SSRF protection).');
        }

        // Verify DNS resolution to avoid resolving to private IP space
        $this->verifyPublicDnsResolution($host);

        // Normalize URL (strip unsafe components and redundant whitespace)
        return $this->normalizeUrl($parsed);
    }

    /**
     * Check if the host name directly represents a forbidden target or loopback.
     */
    public function isForbiddenHost(string $host): bool
    {
        $host = trim($host, '[]'); // Strip IPv6 brackets if present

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
     * Resolve the host via DNS and verify that resolved IPs do not fall into private/restricted ranges.
     *
     * @throws InvalidArgumentException
     */
    public function verifyPublicDnsResolution(string $host): void
    {
        $host = trim($host, '[]');

        // If host is already an IP address
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if ($this->isPrivateOrRestrictedIp($host)) {
                throw new InvalidArgumentException('Direct access to private or reserved IP addresses is prohibited.');
            }
            return;
        }

        // Verify hostname contains valid domain structure
        if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*\.[a-zA-Z]{2,}$/', $host)) {
            throw new InvalidArgumentException('Host name has invalid domain structure.');
        }

        // Resolve IPv4 records
        $records = @dns_get_record($host, DNS_A);
        if ($records === false || empty($records)) {
            // Fallback to gethostbynamel
            $ips = @gethostbynamel($host);
            if ($ips === false || empty($ips)) {
                return;
            }
            foreach ($ips as $ip) {
                if ($this->isPrivateOrRestrictedIp($ip)) {
                    throw new InvalidArgumentException('Host resolves to a private or restricted network address.');
                }
            }
            return;
        }

        foreach ($records as $record) {
            if (isset($record['ip']) && $this->isPrivateOrRestrictedIp($record['ip'])) {
                throw new InvalidArgumentException('Host resolves to a restricted internal IP address.');
            }
        }
    }

    /**
     * Determine if an IP address belongs to a private, loopback, or reserved network range.
     */
    public function isPrivateOrRestrictedIp(string $ip): bool
    {
        // IPv6 Check
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if ($ip === '::1' || str_starts_with($ip, 'fe80:') || str_starts_with($ip, 'fc00:') || str_starts_with($ip, 'fd00:')) {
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
    protected function normalizeUrl(array $parsed): string
    {
        $scheme = $parsed['scheme'] ?? 'https';
        $host = strtolower($parsed['host'] ?? '');
        $port = isset($parsed['port']) && !in_array($parsed['port'], [80, 443], true) ? ':' . $parsed['port'] : '';
        $path = $parsed['path'] ?? '/';
        $query = isset($parsed['query']) ? '?' . $this->cleanQueryString($parsed['query']) : '';

        // Ensure single leading slash on path
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        return "{$scheme}://{$host}{$port}{$path}" . ($query === '?' ? '' : $query);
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
