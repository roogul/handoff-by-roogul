<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Stripe Prices are immutable. A change of amount, currency, or tax behaviour needs a new Price.
 */
final class PricePlan
{
    public static function needsNewPrice(
        ?int $syncedPrice,
        ?string $syncedCurrency,
        ?string $syncedTaxBehavior,
        int $price,
        string $currency,
        string $taxBehavior,
        ?string $existingPriceId,
    ): bool {
        if ($existingPriceId === null || $existingPriceId === '') {
            return true;
        }

        return $syncedPrice !== $price
            || strcasecmp((string)$syncedCurrency, $currency) !== 0
            || $syncedTaxBehavior !== $taxBehavior;
    }
}
