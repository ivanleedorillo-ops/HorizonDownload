<?php

namespace App\Services\Security;

use InvalidArgumentException;

class CurlResolveHelper
{
    /**
     * Format a host, port, and IP address for CURLOPT_RESOLVE.
     * Enforces bracketed syntax for IPv6 addresses as required by libcurl.
     *
     * Format:
     * - IPv4: host:port:address
     * - IPv6: host:port:[address]
     *
     * @param string $host Target hostname (preserved for SNI and TLS certificate validation)
     * @param int $port Port number
     * @param string $ip Validated IP address (IPv4 or IPv6)
     * @return string Formatted CURLOPT_RESOLVE entry
     *
     * @throws InvalidArgumentException
     */
    public static function formatResolveEntry(string $host, int $port, string $ip): string
    {
        $cleanHost = trim($host, '[]');
        $cleanIp = trim($ip, '[]');

        if ($cleanHost === '' || $port <= 0 || $port > 65535) {
            throw new InvalidArgumentException("Invalid host ('{$host}') or port ({$port}) for CURLOPT_RESOLVE.");
        }

        if (filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return "{$cleanHost}:{$port}:{$cleanIp}";
        }

        if (filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return "{$cleanHost}:{$port}:[{$cleanIp}]";
        }

        throw new InvalidArgumentException("Invalid IP address ('{$ip}') for CURLOPT_RESOLVE.");
    }
}
