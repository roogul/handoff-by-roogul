<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * URL-safe bearer tokens. Only the SHA-256 hash is stored.
 */
final class Token
{
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function matches(string $knownHash, string $token): bool
    {
        return hash_equals($knownHash, self::hash($token));
    }
}
