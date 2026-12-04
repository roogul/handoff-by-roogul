<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

use Craft;

/**
 * Cache-backed fixed-window rate limiter for anonymous storefront endpoints.
 *
 * Each bucket counts requests in fixed windows (for example 10:00-11:00), so a window always
 * ends on time no matter how much traffic arrives. The check-and-increment runs under a Craft
 * mutex per bucket, so concurrent bursts cannot all read the same count and slip past the limit.
 *
 * Client IPs come from Craft's Request::getUserIP(), which honours the forwarded-IP headers
 * configured in Craft's `ipHeaders` and `trustedHosts`. Production sites behind a proxy or CDN
 * should set both, so the real client IP is used and spoofed headers are ignored.
 */
final class RateLimit
{
    /** Seconds to wait for a bucket lock before counting without it (fail open, stay available). */
    private const LOCK_WAIT_SECONDS = 2;

    /**
     * Counts one request against every bucket, but only if all of them have room.
     *
     * @param list<array{0: string, 1: int, 2: int}> $limits [bucket, max, windowSeconds] triples
     * @param int|null $decidedAt Set to the time the decision used, so a Retry-After header is
     *     worked out for the same window
     */
    public static function attempt(array $limits, ?int &$decidedAt = null): bool
    {
        $cache = Craft::$app->getCache();
        $mutex = Craft::$app->getMutex();

        // Lock in a fixed order so two requests sharing buckets can't wait on each other.
        $names = [];
        foreach ($limits as [$bucket]) {
            $names[] = 'handoff-by-roogul:rl:' . $bucket;
        }
        $names = array_values(array_unique($names));
        sort($names);
        $held = [];
        foreach ($names as $name) {
            try {
                if ($mutex->acquire($name, self::LOCK_WAIT_SECONDS)) {
                    $held[] = $name;
                }
            } catch (\Throwable $e) {
                // The lock backend is down (for example no spare database connection). Count
                // without the lock rather than failing the storefront request.
                Craft::warning('Rate limit lock unavailable, counting without it: ' . $e->getMessage(), __METHOD__);
            }
        }
        $now = time();
        $decidedAt = $now;

        try {
            $writes = [];
            foreach ($limits as [$bucket, $max, $window]) {
                $key = self::windowKey($bucket, $window, $now);
                $count = (int)$cache->get($key);
                if ($count >= $max) {
                    return false;
                }
                $writes[] = [$key, $count + 1, self::ttl($window, $now)];
            }
            foreach ($writes as [$key, $count, $ttl]) {
                $cache->set($key, $count, $ttl);
            }

            return true;
        } finally {
            foreach (array_reverse($held) as $name) {
                try {
                    $mutex->release($name);
                } catch (\Throwable) {
                    // Released when the connection closes at the end of the request.
                }
            }
        }
    }

    /** @param int|null $decidedAt See attempt() */
    public static function hit(string $bucket, int $max, int $windowSeconds, ?int &$decidedAt = null): bool
    {
        return self::attempt([[$bucket, $max, $windowSeconds]], $decidedAt);
    }

    /** @param int|null $decidedAt See attempt() */
    public static function allowClient(string $action, int $max, int $windowSeconds, ?int &$decidedAt = null): bool
    {
        return self::hit($action . ':' . self::clientKey(), $max, $windowSeconds, $decidedAt);
    }

    /** Hashed client IP. Requests without one share a single 'noip' bucket. */
    public static function clientKey(): string
    {
        $ip = (string)Craft::$app->getRequest()->getUserIP();

        return $ip === '' ? 'noip' : hash('sha256', $ip);
    }

    /** Cache key for the window that contains $now. */
    public static function windowKey(string $bucket, int $windowSeconds, int $now): string
    {
        $window = max(1, $windowSeconds);

        return 'handoff-by-roogul:rl:' . $bucket . ':' . $window . ':' . intdiv($now, $window);
    }

    /** Seconds until the window that contains $now ends: the value for a Retry-After header. */
    public static function secondsUntilReset(int $windowSeconds, int $now): int
    {
        $window = max(1, $windowSeconds);

        return $window - ($now % $window);
    }

    /** Seconds until the window that contains $now ends, plus a little slack. */
    public static function ttl(int $windowSeconds, int $now): int
    {
        $window = max(1, $windowSeconds);

        return $window - ($now % $window) + 5;
    }
}
