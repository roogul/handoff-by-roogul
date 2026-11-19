<?php

declare(strict_types=1);

namespace roogul\handoff\models;

/**
 * Stripe ids and sync status for one entry. The sync table is authoritative.
 */
final class SyncState
{
    public function __construct(
        public readonly ?string $stripeProductId,
        public readonly ?string $stripePriceId,
        public readonly ?int $syncedPrice,
        public readonly ?string $syncedCurrency,
        public readonly ?string $syncedTaxBehavior,
        public readonly string $status,
        public readonly ?string $error,
        public readonly ?string $stripeOfferPriceId = null,
        public readonly ?int $syncedOfferPrice = null,
        public readonly ?string $stripeSalePriceId = null,
        public readonly ?int $syncedSalePrice = null,
    ) {
    }
}
