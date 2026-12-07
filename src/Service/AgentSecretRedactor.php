<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Deterministically redacts secret keys and token-like patterns before storing
 * tool arguments or outputs in the encrypted agent audit log.
 */
final class AgentSecretRedactor
{
    public const MASK = '[REDACTED]';

    private const SENSITIVE_KEY_FRAGMENTS = [
        'token',
        'secret',
        'password',
        'passwd',
        'api_key',
        'apikey',
        'authorization',
        'cookie',
        'credential',
        'private_key',
    ];

    /**
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    public static function redact(array $data): array
    {
        $sanitized = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $sanitized[$key] = self::MASK;
                continue;
            }
            if (is_array($value)) {
                $sanitized[$key] = self::redact($value);
                continue;
            }
            if (is_string($value)) {
                $sanitized[$key] = self::redactString($value);
                continue;
            }
            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    public static function redactString(string $value): string
    {
        $patterns = [
            '/Bearer\s+[A-Za-z0-9._\-]{8,}/i' => 'Bearer '.self::MASK,
            '/\b(?:sk|pk|rk)-[A-Za-z0-9_\-]{12,}\b/' => self::MASK,
            '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{16,}\b/' => self::MASK,
            '/\bAIza[0-9A-Za-z\-_]{20,}\b/' => self::MASK,
            '/([?&](?:ical_token|token|api_key|key|secret)=)[^&\s]+/i' => '$1'.self::MASK,
        ];

        $result = $value;
        foreach ($patterns as $pattern => $replacement) {
            $replaced = preg_replace($pattern, $replacement, $result);
            if (is_string($replaced)) {
                $result = $replaced;
            }
        }

        return $result;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);
        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
