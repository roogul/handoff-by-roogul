<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * What a product delivers after payment.
 *
 * - download: one or more private files, delivered by email and on the order page.
 * - session: a 1-1 session or meeting with no file. Delivered by a confirmation email and
 *   the order page, using the product's session note. Scheduling happens outside the plugin.
 */
final class ProductKind
{
    public const DOWNLOAD = 'download';
    public const SESSION = 'session';

    public static function normalise(?string $value): string
    {
        return $value === self::SESSION ? self::SESSION : self::DOWNLOAD;
    }

    public static function requiresFiles(string $kind): bool
    {
        return self::normalise($kind) === self::DOWNLOAD;
    }

    /**
     * Sessions and downloads need different consent wording, so one Checkout Session can hold only one kind.
     *
     * @param list<string> $kinds
     */
    public static function singleKind(array $kinds): bool
    {
        $unique = array_values(array_unique(array_map(static fn(string $kind) => self::normalise($kind), $kinds)));

        return count($unique) <= 1;
    }
}
