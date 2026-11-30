<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Price rules for a product offered as an upsell.
 *
 * An Offer price is optional. When one is set, the upsell is offered and charged at that price,
 * and it must have reached Stripe first. When none is set, the upsell uses the regular or sale
 * price in effect, which is the same price the product sells for on its own.
 */
final class UpsellPricing
{
    /** Minor units offered for the upsell: the Offer price if set, otherwise the price in effect. */
    public static function amount(?int $offerPrice, ?int $effectivePrice): ?int
    {
        return $offerPrice !== null ? $offerPrice : $effectivePrice;
    }

    /** Stripe Price to charge for the upsell. Null means the upsell cannot be sold yet. */
    public static function stripePriceId(?int $offerPrice, ?string $stripeOfferPriceId, ?string $effectiveStripePriceId): ?string
    {
        return $offerPrice !== null ? $stripeOfferPriceId : $effectiveStripePriceId;
    }

    /**
     * An upsell is offerable when the product is purchasable and, if it has an Offer price, that
     * price has been synced. Otherwise the offer step would charge the wrong amount.
     */
    public static function isOfferable(bool $purchasable, ?int $offerPrice, ?string $stripeOfferPriceId): bool
    {
        if (!$purchasable) {
            return false;
        }

        return $offerPrice === null || ($stripeOfferPriceId !== null && $stripeOfferPriceId !== '');
    }
}
