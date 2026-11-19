<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Short human order references, e.g. RGL-7K3F9Q.
 */
final class Reference
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $chars = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < 6; $i++) {
            $chars .= self::ALPHABET[random_int(0, $max)];
        }

        return 'RGL-' . $chars;
    }

    public static function isValid(string $reference): bool
    {
        return (bool)preg_match('/^RGL-[' . self::ALPHABET . ']{6}$/', $reference);
    }
}
