<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Reads the cookie written by Consent by ROOGUL: {"v":1,"c":["analytics","marketing"],"t":1761742800000}.
 *
 * `v` is the consent version, `c` the granted optional categories and `t` the time of the choice in
 * milliseconds. Anything malformed, from an older consent version or without the category counts as
 * "not granted". The cookie is set by the browser, so this is the buyer's own declaration.
 */
final class ConsentCookie
{
    private const MAX_LENGTH = 4096;

    /** 2100-01-01 in Unix seconds. Anything later is treated as garbage. */
    private const MAX_TIME = 4102444800;

    public static function read(mixed $raw, string $category, ?int $requiredVersion = null): ConsentState
    {
        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_LENGTH || $category === '') {
            return ConsentState::denied();
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            // Some stacks hand the cookie over still URL-encoded.
            $data = json_decode(rawurldecode($raw), true);
        }
        if (!is_array($data)) {
            return ConsentState::denied();
        }

        if ($requiredVersion !== null && (!isset($data['v']) || (int)$data['v'] !== $requiredVersion)) {
            return ConsentState::denied();
        }

        $granted = $data['c'] ?? null;
        if (!is_array($granted) || !in_array($category, $granted, true)) {
            return ConsentState::denied();
        }

        return new ConsentState(true, self::seconds($data['t'] ?? null));
    }

    private static function seconds(mixed $value): ?int
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $value = (int)$value;
        if ($value <= 0) {
            return null;
        }
        // The consent script stores milliseconds.
        $seconds = $value > 100000000000 ? intdiv($value, 1000) : $value;

        return $seconds < self::MAX_TIME ? $seconds : null;
    }
}
