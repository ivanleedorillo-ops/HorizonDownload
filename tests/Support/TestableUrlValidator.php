<?php

namespace Tests\Support;

use App\Services\Security\UrlValidator;
use InvalidArgumentException;
use RuntimeException;

/**
 * Test-only UrlValidator that replaces live DNS network lookups with deterministic local mappings
 * and fails closed on unconfigured hostnames and failed DNS lookups.
 */
class TestableUrlValidator extends UrlValidator
{
    /** @var array<string, array<string>|false> */
    public array $customDnsMap = [];
    public bool $bypassDnsLookup = false;
    public bool $allowLoopback = false;

    public function mockPublicDns(string $host, array $ips): void
    {
        $this->customDnsMap[$host] = $ips;
    }

    public function isPrivateOrRestrictedIp(string $ip): bool
    {
        if ($this->allowLoopback && ($ip === '127.0.0.1' || $ip === '::1')) {
            return false;
        }
        return parent::isPrivateOrRestrictedIp($ip);
    }

    public function isForbiddenHost(string $host): bool
    {
        if ($this->allowLoopback && ($host === '127.0.0.1' || $host === 'localhost' || $host === '::1')) {
            return false;
        }
        return parent::isForbiddenHost($host);
    }

    public function validateAndNormalize(string $rawUrl, bool $enforceAllowlist = false): string
    {
        if ($this->allowLoopback) {
            $parsed = parse_url($rawUrl);
            $host = $parsed['host'] ?? '';
            if ($host === '127.0.0.1' || $host === 'localhost') {
                $this->verifyPublicDnsResolution($host);
                return $rawUrl;
            }
        }
        return parent::validateAndNormalize($rawUrl, $enforceAllowlist);
    }





    /**
     * Known public host simulation mapping for testing.
     * Prevents live DNS queries (dns_get_record / gethostbynamel) during automated tests.
     */
    protected static array $mockPublicDns = [
        'www.youtube.com' => ['142.250.190.46'],
        'youtube.com' => ['142.250.190.46'],
        'm.youtube.com' => ['142.250.190.46'],
        'youtu.be' => ['142.250.190.46'],
        'music.youtube.com' => ['142.250.190.46'],
        'www.tiktok.com' => ['157.240.241.35'],
        'tiktok.com' => ['157.240.241.35'],
        'vt.tiktok.com' => ['157.240.241.35'],
        'vm.tiktok.com' => ['157.240.241.35'],
        'm.tiktok.com' => ['157.240.241.35'],
        'www.tikwm.com' => ['104.21.31.217'],
        'tikwm.com' => ['104.21.31.217'],
        'www.facebook.com' => ['157.240.241.35'],
        'facebook.com' => ['157.240.241.35'],
        'web.facebook.com' => ['157.240.241.35'],
        'm.facebook.com' => ['157.240.241.35'],
        'fb.watch' => ['157.240.241.35'],
        'vimeo.com' => ['142.250.190.46'],
        'www.vimeo.com' => ['142.250.190.46'],
        'example.com' => ['93.184.216.34'],
        'www.example.com' => ['93.184.216.34'],
    ];

    public function resolvePublicIpAddresses(string $host): array
    {
        $host = trim($host, '[]');

        // Direct IP input validation
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if ($this->isPrivateOrRestrictedIp($host)) {
                throw new InvalidArgumentException('Direct access to private or reserved IP addresses is prohibited.');
            }
            return [$host];
        }

        // Domain syntax check
        if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*\.[a-zA-Z]{2,}$/', $host)) {
            throw new InvalidArgumentException('Host name has invalid domain structure.');
        }

        if ($this->bypassDnsLookup) {
            return ['142.250.190.46'];
        }

        // Check custom test-assigned DNS overrides
        if (array_key_exists($host, $this->customDnsMap)) {
            $ips = $this->customDnsMap[$host];
            if ($ips === false || empty($ips)) {
                throw new InvalidArgumentException('Host resolution failed; domain has no valid public IP address.');
            }
            foreach ($ips as $ip) {
                if ($this->isPrivateOrRestrictedIp($ip)) {
                    throw new InvalidArgumentException('Host resolves to a restricted internal IP address.');
                }
            }
            return (array) $ips;
        }

        // Check standard mocked public DNS entries
        if (isset(self::$mockPublicDns[$host])) {
            $ips = self::$mockPublicDns[$host];
            foreach ($ips as $ip) {
                if ($this->isPrivateOrRestrictedIp($ip)) {
                    throw new InvalidArgumentException('Host resolves to a restricted internal IP address.');
                }
            }
            return (array) $ips;
        }

        // Fail closed on unconfigured hostnames to prevent accidental network leakage or bypass
        throw new RuntimeException("TestableUrlValidator: unmapped host '{$host}' encountered in offline test mode. Explicitly configure mockPublicDns or customDnsMap.");
    }

    public function verifyPublicDnsResolution(string $host): void
    {
        $this->resolvePublicIpAddresses($host);
    }
}
