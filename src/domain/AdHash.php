<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Normalising and hashing contact details for ad platforms. Both want SHA-256 hex of a
 * normalised value. Google has one extra rule for Gmail addresses.
 */
final class AdHash
{
    /** Meta: trim and lowercase. */
    public static function emailForMeta(string $email): ?string
    {
        $normalised = strtolower(trim($email));

        return self::valid($normalised) ? hash('sha256', $normalised) : null;
    }

    /** Google: trim, lowercase, no spaces, and no dots in the local part of gmail.com / googlemail.com. */
    public static function emailForGoogle(string $email): ?string
    {
        $normalised = (string)preg_replace('/\s+/', '', strtolower(trim($email)));
        if (!self::valid($normalised)) {
            return null;
        }

        $at = strrpos($normalised, '@');
        $local = substr($normalised, 0, (int)$at);
        $domain = substr($normalised, (int)$at + 1);
        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            $local = str_replace('.', '', $local);
        }

        return hash('sha256', $local . '@' . $domain);
    }

    private static function valid(string $email): bool
    {
        $at = strrpos($email, '@');

        return $email !== '' && $at !== false && $at > 0 && $at < strlen($email) - 1;
    }
}
