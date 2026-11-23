<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

use Craft;

/**
 * Simple cache-backed rate limiter for anonymous storefront endpoints.
 */
final class RateLimit
{
    public static function remaining(string $bucket, int $max): bool
    {
        $count = (int)Craft::$app->getCache()->get(self::key($bucket));

        return $count < $max;
    }

    public static function hit(string $bucket, int $max, int $windowSeconds): bool
    {
        $cache = Craft::$app->getCache();
        $key = self::key($bucket);
        $count = (int)$cache->get($key);
        if ($count >= $max) {
            return false;
        }
        $cache->set($key, $count + 1, max(1, $windowSeconds));

        return true;
    }

    public static function allowClient(string $action, int $max, int $windowSeconds): bool
    {
        $ip = (string)Craft::$app->getRequest()->getUserIP();

        return self::hit($action . ':' . hash('sha256', $ip), $max, $windowSeconds);
    }

    private static function key(string $bucket): string
    {
        return 'handoff-by-roogul:rl:' . $bucket;
    }
}
