<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * The public path prefix for storefront pages (cart, offer, thanks, resend, orders and downloads).
 *
 * Only the URL changes with the prefix. Twig template names such as `handoff/offer` stay the same,
 * so site template overrides keep working.
 */
final class StorefrontRoutes
{
    public const DEFAULT_PREFIX = 'handoff';
    public const MAX_LENGTH = 32;

    /** Segments Craft or the web server already uses at the site root. */
    private const RESERVED = [
        'actions', 'admin', 'api', 'assets', 'cpresources', 'storage', 'templates', 'vendor', 'web',
    ];

    public static function normalise(string $prefix): string
    {
        return strtolower(trim($prefix, " \t\n\r\0\x0B/"));
    }

    /**
     * Why the prefix can't be used, or null when it can. Returns a stable key for the message.
     */
    public static function problem(string $prefix): ?string
    {
        $prefix = self::normalise($prefix);

        if ($prefix === '') {
            return 'required';
        }
        if (strlen($prefix) > self::MAX_LENGTH) {
            return 'too_long';
        }
        // One segment only: a prefix with a slash could swallow entry URLs.
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $prefix)) {
            return 'format';
        }
        if (in_array($prefix, self::RESERVED, true)) {
            return 'reserved';
        }

        return null;
    }

    public static function message(string $problem, string $prefix): string
    {
        return match ($problem) {
            'required' => 'Enter a path, for example shop.',
            'too_long' => 'Keep it to ' . self::MAX_LENGTH . ' characters or fewer.',
            'format' => 'Use one word: letters, numbers and hyphens only, for example shop or ecom.',
            'reserved' => '“' . $prefix . '” is used by Craft or the web server. Choose another path.',
            default => 'That path can’t be used.',
        };
    }

    /**
     * True when an existing section's URI pattern starts with this prefix, so the two would collide.
     *
     * @param iterable<string|null> $sectionUriFormats
     */
    public static function collidesWithUriFormats(string $prefix, iterable $sectionUriFormats): bool
    {
        $prefix = self::normalise($prefix);

        foreach ($sectionUriFormats as $uriFormat) {
            if ($uriFormat === null || $uriFormat === '') {
                continue;
            }
            $first = explode('/', trim($uriFormat, '/'))[0];
            if (strtolower($first) === $prefix) {
                return true;
            }
        }

        return false;
    }
}
