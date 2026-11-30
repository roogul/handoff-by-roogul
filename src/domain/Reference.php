<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Human-readable order references, e.g. RGL-7K3F9Q (random) or RGL-0001 (incrementing).
 */
final class Reference
{
    public const FORMAT_RANDOM = 'random';
    public const FORMAT_INCREMENTING = 'incrementing';
    public const DEFAULT_PREFIX = 'RGL-';
    public const MAX_PREFIX_LENGTH = 16;
    public const MIN_PAD_LENGTH = 1;
    public const MAX_PAD_LENGTH = 10;
    public const DEFAULT_PAD_LENGTH = 4;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function generate(string $prefix = self::DEFAULT_PREFIX): string
    {
        $chars = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < 6; $i++) {
            $chars .= self::ALPHABET[random_int(0, $max)];
        }

        return self::normalisePrefix($prefix) . $chars;
    }

    public static function formatSequence(
        int $number,
        string $prefix = self::DEFAULT_PREFIX,
        int $padLength = self::DEFAULT_PAD_LENGTH,
    ): string {
        $n = max(1, $number);
        $pad = max(self::MIN_PAD_LENGTH, min(self::MAX_PAD_LENGTH, $padLength));

        return self::normalisePrefix($prefix) . str_pad((string)$n, $pad, '0', STR_PAD_LEFT);
    }

    public static function normalisePrefix(string $prefix): string
    {
        return trim($prefix);
    }

    public static function isValidPrefix(string $prefix): bool
    {
        $prefix = self::normalisePrefix($prefix);

        return $prefix === '' || (bool)preg_match('/^[A-Za-z0-9_-]{1,' . self::MAX_PREFIX_LENGTH . '}$/', $prefix);
    }

    public static function isValid(string $reference, string $prefix = self::DEFAULT_PREFIX): bool
    {
        $quoted = preg_quote(self::normalisePrefix($prefix), '/');

        return (bool)preg_match('/^' . $quoted . '[' . self::ALPHABET . ']{6}$/', $reference);
    }

    public static function preview(
        string $format,
        string $prefix = self::DEFAULT_PREFIX,
        int $start = 1,
        int $padLength = self::DEFAULT_PAD_LENGTH,
    ): string {
        if ($format === self::FORMAT_INCREMENTING) {
            return self::formatSequence($start, $prefix, $padLength);
        }

        return self::normalisePrefix($prefix) . '7K3F9Q';
    }
}
