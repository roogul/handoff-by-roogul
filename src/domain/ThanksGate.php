<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

use Craft;

/**
 * Short-lived HMAC gate for post-checkout thanks-page downloads.
 * Stripe session IDs are never accepted as download credentials.
 */
final class ThanksGate
{
    public const TTL_SECONDS = 3600;

    public static function issue(int $orderId, int $ttlSeconds = self::TTL_SECONDS, ?string $key = null): string
    {
        // Allow negative TTL in tests to assert expiry; production callers use positive values.
        $exp = time() + $ttlSeconds;
        $payload = $orderId . '.' . $exp;
        $sig = hash_hmac('sha256', $payload, $key ?? self::key());

        return self::encode($payload . '.' . $sig);
    }

    /**
     * @return int|null Order ID when the gate is valid and unexpired
     */
    public static function orderId(string $token, ?string $key = null): ?int
    {
        $raw = self::decode($token);
        if ($raw === null) {
            return null;
        }
        $parts = explode('.', $raw);
        if (count($parts) !== 3) {
            return null;
        }
        [$orderId, $exp, $sig] = $parts;
        if (!ctype_digit($orderId) || !ctype_digit($exp) || $sig === '') {
            return null;
        }
        $payload = $orderId . '.' . $exp;
        $expected = hash_hmac('sha256', $payload, $key ?? self::key());
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        if ((int)$exp < time()) {
            return null;
        }

        return (int)$orderId;
    }

    private static function key(): string
    {
        return (string)Craft::$app->getConfig()->getGeneral()->securityKey;
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function decode(string $token): ?string
    {
        if ($token === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
            return null;
        }
        $padded = strtr($token, '-_', '+/');
        $pad = strlen($padded) % 4;
        if ($pad > 0) {
            $padded .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($padded, true);

        return is_string($raw) && $raw !== '' ? $raw : null;
    }
}
