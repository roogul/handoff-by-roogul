<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Normalises and validates the email collected on the cart before Stripe Checkout.
 */
final class CheckoutEmail
{
    public static function normalise(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $email = strtolower(trim($value));

        return $email !== '' ? $email : null;
    }

    public static function isValid(?string $email): bool
    {
        return $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
