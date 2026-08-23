<?php

namespace App\Services\Security;

class LogSanitizer
{
    /**
     * Normalized sensitive capability keys that must be hashed in logs.
     */
    protected static array $normalizedCapabilityKeys = [
        'taskid',
        'progresskey',
        'analysisid',
        'selectionid',
        'ticketid',
        'jobid',
        'url',
        'sourceurl',
        'streamurl',
    ];

    /**
     * Generate an irreversible SHA-256 hash for logging sensitive capabilities or URLs.
     */
    public static function hash(?string $value): string
    {
        if ($value === null || $value === '') {
            return 'empty';
        }
        return hash('sha256', $value);
    }

    /**
     * Sanitize an error message, string, or command output to redact URLs, query parameters,
     * bearer tokens, signatures, authorization headers, and cookies before logging.
     */
    public static function sanitizeMessage(?string $message): string
    {
        if ($message === null || $message === '') {
            return '';
        }

        // Redact full URLs
        $sanitized = preg_replace('~https?://[^\s"\'<>]+~i', '[URL_REDACTED]', $message);

        // Redact Authorization and Proxy-Authorization headers completely
        $sanitized = preg_replace(
            '~(?:Authorization|Proxy-Authorization)\s*:\s*[^\r\n]+~i',
            'Authorization: [REDACTED]',
            $sanitized
        );

        // Redact standalone Bearer, Basic, and Digest tokens (including base64 characters +, /, =)
        $sanitized = preg_replace('~Bearer\s+[a-zA-Z0-9+/=_\-\.]+~i', 'Bearer [REDACTED]', $sanitized);
        $sanitized = preg_replace('~Basic\s+[a-zA-Z0-9+/=_\-\.]+~i', 'Basic [REDACTED]', $sanitized);
        $sanitized = preg_replace('~Digest\s+[^\r\n]+~i', 'Digest [REDACTED]', $sanitized);


        // Redact Cookie and Set-Cookie headers
        $sanitized = preg_replace('~(?:Cookie|Set-Cookie)\s*:\s*[^\r\n]+~i', 'Cookie: [REDACTED]', $sanitized);

        // Redact key-value credential and signature pairs (capturing the key and preserving it with [REDACTED] value)
        $sanitized = preg_replace(
            '~((?:token|auth|key|secret|cookie|sig|signature|expires|session_id|sessionId|bearer|X-Amz-Signature|X-Amz-Credential|access_token|refresh_token)\s*=\s*)[^\s"\'&,;]+~i',
            '$1[REDACTED]',
            $sanitized
        );

        return substr($sanitized, 0, 500);
    }

    /**
     * Recursively and defensively sanitize an array of logging context fields.
     * Hashes capability keys and applies sanitizeMessage to all string values.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function sanitizeContext(array $context): array
    {
        $sanitized = [];

        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $sanitized[$key] = self::sanitizeContext($value);
                continue;
            }

            $normalizedKey = strtolower(str_replace(['_', '-'], '', (string) $key));
            $isAlreadyHash = str_ends_with(strtolower((string) $key), 'hash') || str_ends_with(strtolower((string) $key), '_hash');

            if (!$isAlreadyHash && in_array($normalizedKey, self::$normalizedCapabilityKeys, true)) {
                $hashKey = $key . '_hash';
                $sanitized[$hashKey] = self::hash(is_scalar($value) ? (string) $value : '');
                continue;
            }

            // Defensively sanitize ALL string values in context (not only predefined error keys)
            if (is_string($value)) {
                $sanitized[$key] = $isAlreadyHash ? $value : self::sanitizeMessage($value);
                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }
}
