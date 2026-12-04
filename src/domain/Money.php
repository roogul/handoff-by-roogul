<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Minor-unit money helpers. Stripe amounts are integers; GBP uses pence.
 */
final class Money
{
    /**
     * Prices and fixed discounts are stored in signed INT columns. Order amounts, which add up
     * several prices plus tax, are BIGINT.
     */
    public const MAX_STORED_AMOUNT = 2_147_483_647;

    /** @var list<string> */
    private const ZERO_DECIMAL = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    /**
     * Largest price or fixed discount, in minor units, the plugin accepts: what the database
     * columns hold, in every currency.
     *
     * Stripe's own limit depends on the payment method rather than the Price. Most methods
     * take up to 8 digits (99,999,999 minor units); cards take more. Above that, Checkout
     * offers only the methods that accept the amount, so the plugin doesn't block it.
     */
    public static function maxAmount(string $currency): int
    {
        return self::MAX_STORED_AMOUNT;
    }

    public static function exponent(string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? 0 : 2;
    }

    public static function symbol(string $currency): string
    {
        return match (strtoupper($currency)) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => strtoupper($currency) . ' ',
        };
    }

    /**
     * Parse a major-unit decimal string ("12.00") into minor units.
     */
    public static function toMinor(string $major, string $currency): int
    {
        $major = trim($major);
        $negative = str_starts_with($major, '-');
        if ($negative) {
            $major = substr($major, 1);
        }
        // Up to 12 whole digits keeps the minor-unit value well inside a 64-bit int.
        if (!preg_match('/^\d{1,12}(\.\d+)?$/', $major)) {
            throw new \InvalidArgumentException('Invalid amount.');
        }

        $exponent = self::exponent($currency);
        [$whole, $fraction] = array_pad(explode('.', $major, 2), 2, '');
        $fraction = substr(str_pad($fraction, $exponent, '0'), 0, $exponent);
        $minor = ((int)$whole) * (10 ** $exponent) + ($exponent > 0 ? (int)$fraction : 0);

        return $negative ? -$minor : $minor;
    }

    /** Minor units as a major-unit number for ad platforms, for example 1299 GBP becomes 12.99. */
    public static function toMajor(int $minor, string $currency): float
    {
        return self::exponent($currency) === 0 ? (float)$minor : round($minor / 100, 2);
    }

    public static function format(int $minor, string $currency): string
    {
        $exponent = self::exponent($currency);
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);
        $factor = 10 ** $exponent;
        $whole = intdiv($minor, $factor);
        $fraction = $minor % $factor;
        $symbol = self::symbol($currency);

        if ($exponent === 0) {
            return $sign . $symbol . number_format($whole);
        }

        return $sign . $symbol . number_format($whole) . '.' . str_pad((string)$fraction, $exponent, '0', STR_PAD_LEFT);
    }
}
